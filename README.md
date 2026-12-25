# FormRelay for PHP

Create and manage [FormRelay](https://formrelay.app) forms from your own app, read their submissions, and open encrypted ones.

PHP 8.2 or later, with any PSR-18 HTTP client. It finds yours by itself, or takes the one you give it: `new Client($token, new Http\Discovery\Psr18Client($yourClient))`.

```bash
composer require formrelay/sdk
# When your project has no HTTP client yet:
composer require symfony/http-client nyholm/psr7
```

## Forms

Make a personal access token in FormRelay under Your account, AI & API. It reaches every team its user is in, so use an account that is only in the team your app needs, and give the token only the scopes your app uses: `forms:read`, `forms:write`, `submissions:read`, `submissions:write` (mark as read or spam) and `submissions:delete`.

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

// The whole list. The same one twice changes nothing.
$answer = $formrelay->replaceFields($form['id'], $fields);
$answer['meta']['orphaned_destinations']; // Notifications that stopped, as a field they depend on is gone.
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

The submissions of an encrypted form have an `encrypted_payload` and no `data`. A form can also encrypt only some of its fields: then the others are in `data` as usual, `encrypted_fields` names the encrypted ones, and `encrypted_payload` holds all of them. FormRelay can't open it, and neither can the token. An app gets access of its own, from a member of the team.

1. Create the form with `'is_active' => false`.
2. In FormRelay, a member with access opens the form's setup and encrypts it, or some of its fields.
3. The same member connects your app under Settings, Encryption, and picks the form. That takes the app's public key.
4. Switch it on: `$formrelay->updateForm($formId, ['is_active' => true])`.

### Open them in the browser

Best when people read the submissions in your admin: your server only passes the encrypted submissions on, so they don't end up readable in its database, logs or backups. With encryption for some fields that goes for those fields: the others come readable in `data`. Each browser has a key of its own, from [`@formrelay/core/encryption`](https://www.npmjs.com/package/@formrelay/core). It does not protect against someone who takes over your server and changes the page itself.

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
use FormRelay\MissingKeyException;
use FormRelay\UnreadableSubmissionException;

$appKey = AppKey::fromString($_ENV['FORMRELAY_APP_KEY']);
$keys = $formrelay->formKeys($formId, $appKey->id());

// One page. `meta.last_page` in the answer says how many there are.
foreach ($formrelay->submissions($formId, ['page' => 1])['data'] as $submission) {
    try {
        $fields = $submission['encrypted_payload'] === null
            ? [...$submission['data'] ?? [], ...$submission['additional_data'] ?? []]
            : $appKey->open($submission, $keys);
    } catch (MissingKeyException|UnreadableSubmissionException $e) {
        // Skip this one, not the rest.
    }
}
```

`open()` throws a `MissingKeyException` when the team did not give your app the key, and an `UnreadableSubmissionException` when the submission can't be opened. Always catch that one: anyone can send your form something that nobody can open. The fields are what the visitor sent and FormRelay could not check them, so validate and escape them like any other input.

When the form encrypts only some fields, `open()` still returns all of them. It doesn't use the readable ones in `data`, which someone could have changed.

### Encrypt one more field

Once a member made the form encrypt some of its fields, your app can add to them, with `is_encrypted` on a field of `replaceFields()`. It can't take one out: only a member can, in FormRelay. A website with an `encryptionPin` lists the fields that it may send unencrypted, so take the field out of that list too.

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```

`tests/encryption.json` comes from [`@formrelay/core`](https://github.com/FormRelay/js/tree/main/packages/core/test-vectors), so both packages are checked against the same encrypted data.
