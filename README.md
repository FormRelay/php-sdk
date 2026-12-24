# FormRelay for PHP

Create and manage [FormRelay](https://formrelay.app) forms from your own app, read their submissions, and open encrypted ones.

PHP 8.2 or later, with any PSR-18 HTTP client.

```bash
composer require formrelay/sdk
# When your project has no HTTP client yet:
composer require symfony/http-client nyholm/psr7
```

## Forms

Make a personal access token in FormRelay under Your account, AI & API. It reaches every team its user is in, so use an account that is only in the team your app needs.

```php
use FormRelay\Client;

$formrelay = new Client(token: $_ENV['FORMRELAY_TOKEN']);

$form = $formrelay->createForm($teamId, [
    'name' => 'Contact',
    'origins' => ['https://example.com'],
    'fields' => [
        ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'is_required' => true],
        ['name' => 'message', 'label' => 'Message', 'type' => 'textarea'],
    ],
]);

$formrelay->updateForm($form['id'], ['retention_days' => 30]);
$formrelay->replaceFields($form['id'], $fields); // The whole list. The same one twice changes nothing.
```

Calling `createForm()` twice makes two forms, so store the ID. Answers are the arrays of the API, as [documented](https://formrelay.app/docs/api-manage-forms). When it refuses, you get an `ApiException` with the `status` and, for wrong values, the `errors` by key.

Show the form on your website with [`@formrelay/core`](https://www.npmjs.com/package/@formrelay/core), or its Vue or Nuxt package.

## Submissions

```php
$page = $formrelay->submissions($formId, ['page' => 1, 'per_page' => 50, 'filter' => ['is_read' => false]]);

foreach ($page['data'] as $submission) {
    $submission['data']['email'];
}

$formrelay->markSubmission($formId, $submissionId, ['is_read' => true]);
$formrelay->deleteSubmission($formId, $submissionId);
```

Who may see which form is up to your app: the token reads them all. When a form ID comes from the browser, check that it is one of yours.

## Encrypted forms

The submissions of an encrypted form have an `encrypted_payload` and no `data`. FormRelay can't open them, and neither can the token. An app gets access of its own, from a member of the team.

1. Create the form with `'is_active' => false`.
2. In FormRelay, a member with access opens the form's setup and encrypts it.
3. The same member connects your app under Settings, Encryption, and picks the form. That takes the app's public key.
4. Switch it on: `$formrelay->updateForm($formId, ['is_active' => true])`.

### Open them in the browser

Best when people read the submissions in your admin: your server passes on what it can't read. Each browser has a key of its own, from [`@formrelay/core/encryption`](https://www.npmjs.com/package/@formrelay/core).

```php
return new JsonResponse([
    'submissions' => $formrelay->submissions($formId)['data'],
    'keys' => $formrelay->formKeys($formId, $appKeyIdOfTheBrowser),
]);
```

### Open them on your server

For when your app has to do something with the contents. Whoever gets into your server can then read them too.

```bash
vendor/bin/formrelay-key
```

```php
use FormRelay\AppKey;

$appKey = AppKey::fromString($_ENV['FORMRELAY_APP_KEY']);
$keys = $formrelay->formKeys($formId, $appKey->id());

foreach ($formrelay->submissions($formId)['data'] as $submission) {
    $fields = $submission['encrypted_payload'] === null
        ? [...$submission['data'] ?? [], ...$submission['additional_data'] ?? []]
        : $appKey->open($submission, $keys);
}
```

`open()` throws a `MissingKeyException` when the team did not give your app the key, and an `UnreadableSubmissionException` when the submission can't be opened. The fields are what the visitor sent and FormRelay could not check them, so validate and escape them like any other input.

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```

`tests/encryption.json` comes from [`@formrelay/core`](https://github.com/FormRelay/js/tree/main/packages/core/test-vectors), so both packages are checked against the same encrypted data.
