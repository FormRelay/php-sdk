<?php

declare(strict_types=1);

namespace FormRelay;

use Composer\InstalledVersions;
use Http\Discovery\Psr18Client;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * The FormRelay API, with a personal access token. Answers are the arrays of
 * the API itself, as documented on https://formrelay.app/docs.
 *
 * Every method throws an ApiException when the API refuses, and the HTTP
 * client's own exception when it can't be reached.
 *
 * @phpstan-type Team array{id: string, name: string}
 * @phpstan-type Field array{name: string, label: string, type: string, is_required?: bool, is_encrypted?: bool, options?: list<string>, column_span?: int}
 * @phpstan-type Form array{id: string, team_id: string, name: string, is_active: bool, public_key: string, encryption: 'off'|'optional'|'required'|'fields', fields: list<Field>, origins: list<string>, ...}
 * @phpstan-type Submission array{id: string, form_id: string, data: array<string, mixed>|null, additional_data: array<string, mixed>|null, encrypted_payload: string|null, encrypted_fields: list<string>, is_read: bool, marked_as_spam: bool, created_at: string, updated_at: string}
 * @phpstan-type FormKey array{kid: string, wrapped_key: string, is_current: bool}
 * @phpstan-type Meta array{current_page: int, last_page: int, per_page: int, total: int, ...}
 */
final readonly class Client
{
    /** Kept out of dumps and serialized objects. */
    private SensitiveParameterValue $token;

    /**
     * @param  ClientInterface&RequestFactoryInterface&StreamFactoryInterface  $http  Such as Symfony's Psr18Client. Found by itself when you leave it out.
     */
    public function __construct(
        #[SensitiveParameter] string $token,
        private ClientInterface&RequestFactoryInterface&StreamFactoryInterface $http = new Psr18Client,
        private string $url = 'https://formrelay.app',
    ) {
        $token = trim($token);

        // An HTTP client would refuse it too, but can quote it in the message.
        if (preg_match('/^[\x21-\x7e]+$/D', $token) !== 1) {
            throw new InvalidArgumentException('This is not a personal access token of FormRelay.');
        }

        $this->token = new SensitiveParameterValue($token);
    }

    /**
     * The teams that the token's user is in.
     *
     * @return list<Team>
     */
    public function teams(): array
    {
        return $this->request('GET', 'teams')['data'];
    }

    /**
     * One page of a team's forms, by name.
     *
     * @param  array{page?: int, per_page?: int}  $query
     * @return array{data: list<Form>, meta: Meta, ...}
     */
    public function forms(string $team, array $query = []): array
    {
        return $this->request('GET', 'teams/' . self::id($team) . '/forms', query: $query);
    }

    /** @return Form */
    public function form(string $form): array
    {
        return $this->request('GET', 'forms/' . self::id($form))['data'];
    }

    /**
     * Calling this twice makes two forms, so store the ID.
     *
     * @param  array{name: string, description?: string|null, origins?: list<string>, fields?: list<Field>, is_active?: bool, notify_me?: bool}  $form
     * @return Form
     */
    public function createForm(string $team, array $form): array
    {
        return $this->request('POST', 'teams/' . self::id($team) . '/forms', $form)['data'];
    }

    /**
     * Only the settings that you pass change.
     *
     * @param  non-empty-array<string, mixed>  $settings
     * @return Form
     */
    public function updateForm(string $form, array $settings): array
    {
        return $this->request('PATCH', 'forms/' . self::id($form), $settings)['data'];
    }

    /**
     * The whole list, in order: a field that you leave out is deleted. The
     * same list twice changes nothing.
     *
     * Look at `orphaned_destinations`: the notifications with a condition on a
     * field that is gone. They never send until someone changes them.
     *
     * @param  list<Field>  $fields
     * @return array{data: Form, meta: array{orphaned_destinations: list<string>}}
     */
    public function replaceFields(string $form, array $fields): array
    {
        return $this->request('PUT', 'forms/' . self::id($form) . '/fields', ['fields' => $fields]);
    }

    /**
     * The websites that may submit, all of them.
     *
     * @param  list<string>  $origins
     * @return Form
     */
    public function replaceOrigins(string $form, array $origins): array
    {
        return $this->request('PUT', 'forms/' . self::id($form) . '/origins', ['origins' => $origins])['data'];
    }

    /**
     * One page of submissions, the newest first.
     *
     * @param  array{page?: int, per_page?: int, sort?: 'created_at_desc'|'created_at_asc', filter?: array{is_read?: bool, marked_as_spam?: bool, created_after?: string, created_before?: string}}  $query
     * @return array{data: list<Submission>, meta: Meta, ...}
     */
    public function submissions(string $form, array $query = []): array
    {
        return $this->request('GET', 'forms/' . self::id($form) . '/submissions', query: $query);
    }

    /** @return Submission */
    public function submission(string $form, string $submission): array
    {
        return $this->request('GET', 'forms/' . self::id($form) . '/submissions/' . self::id($submission));
    }

    /**
     * Mark it read or unread, as spam or not.
     *
     * @param  array{is_read?: bool, marked_as_spam?: bool}  $marks
     */
    public function markSubmission(string $form, string $submission, array $marks): void
    {
        $this->request('PATCH', 'forms/' . self::id($form) . '/submissions/' . self::id($submission), $marks);
    }

    /**
     * Move it to the trash, where the dashboard can restore it.
     */
    public function deleteSubmission(string $form, string $submission): void
    {
        $this->request('DELETE', 'forms/' . self::id($form) . '/submissions/' . self::id($submission));
    }

    /**
     * The keys of an encrypted form, locked to an app: this one's AppKey, or
     * that of a browser. Empty when the team did not give the app this form.
     *
     * @param  string  $app  The ID of the app's key.
     * @return list<FormKey>
     */
    public function formKeys(string $form, string $app): array
    {
        return $this->request('GET', 'forms/' . self::id($form) . '/keys', query: ['app' => $app])['data'];
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @return mixed The array in the shape that the API documents for this endpoint.
     *
     * @throws ApiException
     * @throws ClientExceptionInterface
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): mixed
    {
        // PHP writes false as an empty string.
        array_walk_recursive($query, function (mixed &$value): void {
            $value = is_bool($value) ? var_export($value, true) : $value;
        });

        $request = $this->http
            ->createRequest($method, rtrim($this->url, '/') . "/api/v1/{$path}" . ($query === [] ? '' : '?' . http_build_query($query, arg_separator: '&')))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . $this->token->getValue())
            ->withHeader('User-Agent', 'formrelay-php/' . InstalledVersions::getPrettyVersion('formrelay/sdk'));

        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->http->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
        }

        $response = $this->http->sendRequest($request);
        $status = $response->getStatusCode();

        if ($status === 204) {
            return [];
        }

        try {
            $answer = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $answer = null;
        }

        if ($status >= 200 && $status < 300 && is_array($answer)) {
            return $answer;
        }

        throw ApiException::from($status, is_array($answer) ? $answer : []);
    }

    /**
     * IDs often come from a URL, and one like `../teams` would reach another
     * endpoint.
     */
    private static function id(string $id): string
    {
        return preg_match('/^[0-9a-z]{26}$/iD', $id) === 1
            ? $id
            : throw new InvalidArgumentException('This is not an ID of FormRelay.');
    }
}
