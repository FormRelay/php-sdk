<?php

declare(strict_types=1);

use FormRelay\ApiException;
use FormRelay\Client;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

const FORM = '01JGE2EFXTVRE000000000000A';
const SUBMISSION = '01JGE2EFXTVRE000000000000B';

function client(MockResponse $response): Client
{
    return new Client('secret-token', new Psr18Client(new MockHttpClient($response)));
}

function answer(array $body, int $status = 200): MockResponse
{
    return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status]);
}

it('sends each request to its endpoint', function (Closure $call, string $method, string $path, ?array $body = null) {
    $response = $method === 'DELETE' || $method === 'PATCH' && str_contains($path, 'submissions')
        ? new MockResponse('', ['http_code' => 204])
        : answer(['data' => ['id' => FORM]]);
    $call(client($response));

    $options = $response->getRequestOptions();

    expect($response->getRequestMethod())->toBe($method)
        ->and($response->getRequestUrl())->toBe("https://formrelay.app/api/v1/{$path}")
        ->and($options['normalized_headers']['authorization'])->toBe(['Authorization: Bearer secret-token'])
        ->and($options['normalized_headers']['accept'])->toBe(['Accept: application/json'])
        ->and($options['normalized_headers']['content-type'] ?? null)->toBe($body === null ? null : ['Content-Type: application/json'])
        ->and(($options['body'] ?? '') === '' ? null : json_decode($options['body'], true))->toBe($body);
})->with([
    'teams' => [fn (Client $api) => $api->teams(), 'GET', 'teams'],
    'forms' => [fn (Client $api) => $api->forms(FORM, ['page' => 2]), 'GET', 'teams/' . FORM . '/forms?page=2'],
    'form' => [fn (Client $api) => $api->form(FORM), 'GET', 'forms/' . FORM],
    'createForm' => [fn (Client $api) => $api->createForm(FORM, ['name' => 'Tours']), 'POST', 'teams/' . FORM . '/forms', ['name' => 'Tours']],
    'updateForm' => [fn (Client $api) => $api->updateForm(FORM, ['is_active' => true]), 'PATCH', 'forms/' . FORM, ['is_active' => true]],
    'replaceFields' => [fn (Client $api) => $api->replaceFields(FORM, []), 'PUT', 'forms/' . FORM . '/fields', ['fields' => []]],
    'replaceOrigins' => [fn (Client $api) => $api->replaceOrigins(FORM, ['https://example.com']), 'PUT', 'forms/' . FORM . '/origins', ['origins' => ['https://example.com']]],
    'submissions' => [fn (Client $api) => $api->submissions(FORM, ['filter' => ['is_read' => false]]), 'GET', 'forms/' . FORM . '/submissions?filter%5Bis_read%5D=false'],
    'submission' => [fn (Client $api) => $api->submission(FORM, SUBMISSION), 'GET', 'forms/' . FORM . '/submissions/' . SUBMISSION],
    'markSubmission' => [fn (Client $api) => $api->markSubmission(FORM, SUBMISSION, ['is_read' => true]), 'PATCH', 'forms/' . FORM . '/submissions/' . SUBMISSION, ['is_read' => true]],
    'deleteSubmission' => [fn (Client $api) => $api->deleteSubmission(FORM, SUBMISSION), 'DELETE', 'forms/' . FORM . '/submissions/' . SUBMISSION],
    'formKeys' => [fn (Client $api) => $api->formKeys(FORM, 'an-app'), 'GET', 'forms/' . FORM . '/keys?app=an-app'],
]);

it('sends every filter, whatever PHP is set to', function () {
    ini_set('arg_separator.output', '&amp;');
    $response = answer(['data' => []]);
    client($response)->submissions(FORM, ['page' => 2, 'per_page' => 50]);

    expect($response->getRequestUrl())->toEndWith('?page=2&per_page=50');
})->after(fn () => ini_restore('arg_separator.output'));

it('says which notifications stopped', function () {
    $answer = ['data' => ['id' => FORM], 'meta' => ['orphaned_destinations' => ['Sales']]];

    expect(client(answer($answer))->replaceFields(FORM, []))->toBe($answer);
});

it('takes a token from a file, and never shows it', function () {
    $response = answer(['data' => []]);
    $client = new Client("secret-token\n", new Psr18Client(new MockHttpClient($response)));
    $client->teams();

    expect($response->getRequestOptions()['normalized_headers']['authorization'])->toBe(['Authorization: Bearer secret-token'])
        ->and(print_r($client, true) . var_export($client, true))->not->toContain('secret-token')
        ->and(fn () => new Client("secret\ntoken"))->toThrow(function (InvalidArgumentException $e) {
            expect($e->getMessage())->not->toContain('secret');
        });
});

it('says what the API refused', function () {
    $response = answer(['detail' => 'The name is required.', 'errors' => ['name' => ['The name is required.']]], 422);

    expect(fn () => client($response)->createForm(FORM, ['name' => '']))->toThrow(function (ApiException $e) {
        expect($e->getMessage())->toBe('The name is required.')
            ->and($e->status)->toBe(422)
            ->and($e->errors)->toBe(['name' => ['The name is required.']]);
    });
});

it('fails on an answer that is not from the API', function (int $status) {
    client(new MockResponse('<html>', ['http_code' => $status]))->teams();
})->with([200, 502])->throws(ApiException::class, 'FormRelay answered with HTTP');

it('sends nothing for an ID that would reach another endpoint', function (string $id) {
    $http = new MockHttpClient;

    expect(fn () => (new Client('secret-token', new Psr18Client($http)))->form($id))->toThrow(InvalidArgumentException::class)
        ->and($http->getRequestsCount())->toBe(0);
})->with(['', '..', '../teams', FORM . "\n", FORM . '/keys']);
