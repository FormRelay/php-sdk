<?php

declare(strict_types=1);

namespace FormRelay;

use InvalidArgumentException;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\Base64UrlSafe;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\ECDHES;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer;
use Jose\Component\KeyManagement\JWKFactory;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

/**
 * The private key of an app that a team lets open the encrypted submissions
 * of some of its forms.
 *
 * Whoever has it and the submissions can read them. When people read them in
 * their browser, give each browser a key with `@formrelay/core/encryption`
 * instead, so that your server never holds one.
 */
final readonly class AppKey
{
    /** Kept out of dumps and serialized objects. */
    private SensitiveParameterValue $key;

    private function __construct(#[SensitiveParameter] JWK $key)
    {
        $this->key = new SensitiveParameterValue($key);
    }

    public static function generate(): self
    {
        return new self((new JWKFactory)->ec('P-256'));
    }

    /**
     * @param  string  $key  What toString() gave.
     */
    public static function fromString(#[SensitiveParameter] string $key): self
    {
        try {
            return self::fromJwk(json_decode(Base64UrlSafe::decodeNoPadding(trim($key)), true, flags: JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Without the cause, which can quote the key.
            throw new InvalidArgumentException('This is not the private key of an app.');
        }
    }

    /**
     * The private key, to keep in a secret store or the environment.
     */
    public function toString(): string
    {
        return Base64UrlSafe::encodeUnpadded(json_encode($this->jwk(), JSON_THROW_ON_ERROR));
    }

    /**
     * What the team enters where it connects the app.
     */
    public function publicKey(): string
    {
        return json_encode($this->jwk()->toPublic(), JSON_THROW_ON_ERROR);
    }

    /**
     * What FormRelay calls this key, for Client::formKeys().
     */
    public function id(): string
    {
        return $this->jwk()->thumbprint('sha256');
    }

    /**
     * The fields as the visitor sent them. FormRelay could not check them, so
     * treat them as input from a stranger. These are all fields, also when the
     * form encrypts only some: nothing else in the submission is looked at.
     *
     * @param  array{form_id: string, encrypted_payload: string|null, ...}  $submission
     * @param  list<array{kid: string, wrapped_key: string, ...}>  $formKeys  From Client::formKeys(), with this key's ID.
     * @return array<string, mixed>
     *
     * @throws MissingKeyException when the team did not give this app the key
     * @throws UnreadableSubmissionException
     */
    public function open(array $submission, array $formKeys): array
    {
        $block = $submission['encrypted_payload'] ?? throw new InvalidArgumentException('This submission is not encrypted: its fields are in `data` and `additional_data`.');
        $form = $submission['form_id'];

        try {
            $kid = (new CompactSerializer)->unserialize($block)->getSharedProtectedHeader()['kid'] ?? null;
        } catch (Throwable $e) {
            throw new UnreadableSubmissionException($e->getMessage());
        }

        if (! is_string($kid)) {
            throw new UnreadableSubmissionException('It does not say which key it is locked with.');
        }

        $locked = array_column($formKeys, 'wrapped_key', 'kid')[$kid] ?? throw new MissingKeyException;

        try {
            $formKey = self::fromJwk(self::unlock($locked, $this->jwk(), 'formrelay-key+jwe', $form));
            $content = self::unlock($block, $formKey->jwk(), 'formrelay-submission+jwe', $form);
        } catch (Throwable $e) {
            // Without the cause: its stack trace can hold what was submitted.
            throw new UnreadableSubmissionException($e->getMessage());
        }

        return ($content['v'] ?? null) === 1 && is_array($content['fields'] ?? null)
            ? $content['fields']
            : throw new UnreadableSubmissionException('It is from a later version of FormRelay.');
    }

    private function jwk(): JWK
    {
        return $this->key->getValue();
    }

    /**
     * Throws unless the block is of this kind and for this form, so one can't
     * pass for another.
     *
     * @return array<string, mixed>
     */
    private static function unlock(string $block, #[SensitiveParameter] JWK $key, string $type, string $form): array
    {
        $jwe = (new CompactSerializer)->unserialize($block);
        $header = $jwe->getSharedProtectedHeader();
        $expected = ['alg' => 'ECDH-ES', 'enc' => 'A256GCM', 'typ' => $type, 'form' => $form, 'kid' => $key->thumbprint('sha256')];

        // Anything else in it, such as `crit`, would mean something that we don't do.
        if (array_diff_key($header, $expected, ['epk' => true]) !== [] || array_replace($expected, array_intersect_key($header, $expected)) !== $expected || count($header) !== 6) {
            throw new InvalidArgumentException('This block is not for this form and this key.');
        }

        $result = (new JWEDecrypter(new AlgorithmManager([new ECDHES, new A256GCM])))->decrypt($jwe, $key, 0);

        if (! $result->isDecrypted()) {
            throw new InvalidArgumentException('This key does not open the block.');
        }

        return json_decode((string) $result->getJwe()->getPayload(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function fromJwk(#[SensitiveParameter] mixed $jwk): self
    {
        $numbers = is_array($jwk) ? array_intersect_key($jwk, ['x' => true, 'y' => true, 'd' => true]) : [];

        foreach ($numbers as $number) {
            if (! is_string($number) || strlen(Base64UrlSafe::decodeNoPadding($number)) !== 32) {
                $numbers = [];
            }
        }

        return count($numbers) === 3
            ? new self(new JWK(['kty' => 'EC', 'crv' => 'P-256', ...$numbers]))
            : throw new InvalidArgumentException('This is not a private key.');
    }
}
