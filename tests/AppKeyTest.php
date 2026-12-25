<?php

declare(strict_types=1);

use FormRelay\AppKey;
use FormRelay\MissingKeyException;
use FormRelay\UnreadableSubmissionException;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\Base64UrlSafe;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\ECDHES;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\Serializer\CompactSerializer;

/** What `@formrelay/core` made, whose tests use the same file. */
function vectors(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/encryption.json'), true, flags: JSON_THROW_ON_ERROR);
}

function appKey(): AppKey
{
    return AppKey::fromString(Base64UrlSafe::encodeUnpadded(json_encode(vectors()['app_key']['private'], JSON_THROW_ON_ERROR)));
}

/** @param array<string, mixed> $header */
function block(mixed $content, array $header = []): string
{
    $key = new JWK(vectors()['form_key']['public']);
    $jwe = (new JWEBuilder(new AlgorithmManager([new ECDHES, new A256GCM])))
        ->withPayload(json_encode($content, JSON_THROW_ON_ERROR))
        ->withSharedProtectedHeader([
            'alg' => 'ECDH-ES', 'enc' => 'A256GCM', 'typ' => 'formrelay-submission+jwe',
            'form' => vectors()['form'], 'kid' => $key->thumbprint('sha256'), ...$header,
        ])
        ->addRecipient($key)
        ->build();

    return (new CompactSerializer)->serialize($jwe);
}

function open(string $block): array
{
    return appKey()->open(['form_id' => vectors()['form'], 'encrypted_payload' => $block], [vectors()['form_key_copy']]);
}

it('opens what the JavaScript package locked', function () {
    expect(open(vectors()['submission']))->toBe(vectors()['fields'])
        ->and(appKey()->id())->toBe(vectors()['app_key']['kid']);
});

it('takes nothing from what is next to the block', function () {
    $submission = ['form_id' => vectors()['form'], 'data' => ['naam' => 'forged'], 'additional_data' => ['iban' => 'forged'], 'encrypted_payload' => vectors()['submission']];

    expect(appKey()->open($submission, [vectors()['form_key_copy']]))->toBe(vectors()['fields']);
});

it('makes a key that survives being stored, and shows only its public half', function () {
    $key = AppKey::generate();

    expect(AppKey::fromString($key->toString())->toString())->toBe($key->toString())
        ->and(json_decode($key->publicKey(), true))->toHaveKeys(['kty', 'crv', 'x', 'y'])->not->toHaveKey('d')
        ->and(AppKey::generate()->id())->not->toBe($key->id());
});

it('keeps the private key out of dumps and queued jobs', function () {
    $secret = vectors()['app_key']['private']['d'];

    expect(print_r(appKey(), true) . var_export(appKey(), true))->not->toContain($secret)
        ->and(fn () => serialize(appKey()))->toThrow(Exception::class);
});

it('refuses what is not a private key', function (string $key) {
    AppKey::fromString($key);
})->with([
    'nothing' => '',
    'a public key' => fn () => Base64UrlSafe::encodeUnpadded(appKey()->publicKey()),
    'something else' => 'bnVsbA',
    'a number that is too short' => fn () => Base64UrlSafe::encodeUnpadded(json_encode([...vectors()['app_key']['private'], 'd' => 'AQAB'], JSON_THROW_ON_ERROR)),
])->throws(InvalidArgumentException::class, 'This is not the private key of an app.');

it('says so when the app was not given the key', function () {
    appKey()->open(['form_id' => vectors()['form'], 'encrypted_payload' => vectors()['submission']], []);
})->throws(MissingKeyException::class);

it('does not open with the key of another app', function () {
    AppKey::generate()->open(['form_id' => vectors()['form'], 'encrypted_payload' => vectors()['submission']], [vectors()['form_key_copy']]);
})->throws(UnreadableSubmissionException::class);

it('refuses a submission of another form', function () {
    appKey()->open(['form_id' => '01JGE2EFXTVRE000000000000B', 'encrypted_payload' => vectors()['submission']], [vectors()['form_key_copy']]);
})->throws(UnreadableSubmissionException::class, 'not for this form');

it('refuses a block that was changed', function () {
    [$header, $key, $iv, $contents, $tag] = explode('.', vectors()['submission']);
    $contents[10] = $contents[10] === 'A' ? 'B' : 'A';

    open("{$header}.{$key}.{$iv}.{$contents}.{$tag}");
})->throws(UnreadableSubmissionException::class);

it('refuses a tag that is cut short', function () {
    [$header, $key, $iv, $contents, $tag] = explode('.', vectors()['submission']);
    $short = Base64UrlSafe::encodeUnpadded(substr(Base64UrlSafe::decodeNoPadding($tag), 0, 4));

    open("{$header}.{$key}.{$iv}.{$contents}.{$short}");
})->throws(UnreadableSubmissionException::class);

it('never shows another kind of block as a submission', function (array $header) {
    open(block(['v' => 1, 'fields' => ['a' => 'b']], $header));
})->with([
    'a locked key' => [['typ' => 'formrelay-key+jwe']],
    'one with more in its header' => [['cty' => 'x']],
])->throws(UnreadableSubmissionException::class, 'not for this form');

it('refuses contents of a later version', function () {
    expect(open(block(['v' => 1, 'fields' => ['a' => 'b']])))->toBe(['a' => 'b']);

    open(block(['v' => 2, 'fields' => []]));
})->throws(UnreadableSubmissionException::class, 'later version');

it('refuses a block that names another key than the one it is locked with', function () {
    appKey()->open(
        ['form_id' => vectors()['form'], 'encrypted_payload' => block(['v' => 1, 'fields' => []], ['kid' => 'another'])],
        [['kid' => 'another'] + vectors()['form_key_copy']],
    );
})->throws(UnreadableSubmissionException::class, 'not for this form');

it('refuses what is not a block', function (string $block) {
    open($block);
})->with([
    'text' => 'nonsense',
    'one with a key ID that is not text' => fn () => block([], ['kid' => ['a']]),
])->throws(UnreadableSubmissionException::class);
