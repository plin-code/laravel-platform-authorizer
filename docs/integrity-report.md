# Integrity report

[Back to the README](../README.md)

Once an hour the installation sends the authorizer a short report: a flat list of facts about the package and its configuration, mostly hashes. The report is signed with a key pair that belongs to the installation. The vendor compares each report with the previous one, so a change made on the customer's server shows up on the vendor's side.

## What it is for, and what it cannot prove

The customer owns the server, the database and the code. Whoever owns the code can build a report by hand: copy the previous one, or change the package so that it keeps sending the facts of an untouched installation. The secret key that signs the report sits on the same server (in the database, encrypted with the application key), so the customer holds it too.

The signature proves one thing: the report comes from whoever holds the secret key of this installation. That keeps strangers out, since nobody else can send reports in the name of the installation. It does not prove that the facts are true, and it does not tell the vendor apart from the customer: the customer owns the server and therefore the key, so a signed report is still that party's claim.

What the report does is raise the bar. Before, editing a file in `vendor`, switching the Pennant store, widening the protected namespaces or changing the keys could go unnoticed. With the report, the same edit is seen unless somebody also forges the report, which is a deliberate act and not an oversight. Silent tampering becomes deliberate falsification, and nothing more.

Do not build a decision on a single report being genuine. Use a change between two reports as a reason to look closer. See [How it works](how-it-works.md) for the other limits of the package.

## The report key

The installation generates an Ed25519 key pair the first time it needs one (with `ext-sodium`, which the package already requires) and keeps it in the `report_keys` table, one row per installation slug. The public key is stored as it is, the secret key encrypted with Laravel's encrypter, so it needs the `APP_KEY`. The secret key is never logged, printed or put in an exception message.

* **Migration.** The key needs its own table. Publish and run the migrations again after an upgrade: `php artisan vendor:publish --tag=platform-authorizer-migrations`, then `php artisan migrate`.
* **Another installation slug.** A row written for another slug is ignored. A database copied to another installation does not reuse the old key: a new pair is generated for the new slug.
* **A secret that cannot be decrypted** (the `APP_KEY` changed, the row was damaged) is replaced by a new pair, which starts as not enrolled.

### Enrolment

The authorizer only takes a public key from a request that carries the assertion of an authorized platform session, exactly like a flag write. So the key is enrolled while the vendor is in the panel, never by the installation on its own:

* right after the callback accepts an assertion, and
* as a fallback, on the first authorized request to a protected route when the local row says the key is not enrolled.

It happens at most once per key pair. The package records locally that it succeeded and when (`enrolled_at`). A failed enrolment never blocks the panel: it is logged with `endpoint` `report_key.write` and the `status`, and tried again on a later authorized request, but not more often than every five minutes (a visit right after the vendor comes back from the authorizer tries at once).

Until the key is enrolled the command sends nothing: it prints that the report key is enrolled the next time the vendor opens the platform panel, logs it and exits with 1. When the authorizer answers a report with 409 (no key enrolled) or 401 (a signature it does not accept, for instance after the key was replaced), the local pair is marked as not enrolled, so the next authorized visit enrols it again.

## What is sent

```
POST <url>/v1/reports/<installation>
Content-Type: application/jose

<compact JWS, header {"alg":"EdDSA","typ":"JWT"}>
```

The payload of the token is:

```
{"v":1,"product":"acme-crm","sent_at":1790000000,"manifest_ver":4,"facts":{"pkg.version":"v0.2.0", ...},"aud":"https://authorizer.example.com","ins":"acme-crm-rossi"}
```

`manifest_ver` is the version of the stored manifest when it verifies, and `null` otherwise. `aud` is the configured `url` and `ins` the installation slug, so a report cannot be replayed on another authorizer or for another installation. The payload is never larger than 8 KB, and the signed body never larger than 12 KB. The exact format and the answers are in [Protocol](protocol.md).

## Facts of the package

Every fact is computed on its own. When one cannot be computed its value is `unavailable`, the failure is logged with the name of the fact, and the rest of the report is still sent.

| Fact | Value |
| --- | --- |
| `pkg.version` | The installed version of this package, from Composer. |
| `pkg.reference` | The source reference (the commit) Composer installed. |
| `pkg.source` | A sha256 over every file in the `src` folder of the package (sorted relative paths and contents), so an edit inside `vendor` shows up. |
| `pkg.keys` | A sha256 over the key ids and public keys in `keys`, sorted by key id. |
| `pkg.report_key` | The sha256 of the raw 32 byte public key of the installation, which the vendor can compare with the key it enrolled. |
| `pkg.config` | A sha256 over the settings that decide the checks: `url`, `product`, `guard`, `expired_status`, `livewire_grace_seconds`, `protected_livewire_namespaces`, `except_routes`, `global_scope`, `route_prefix` and `middleware`. The lists whose order means nothing are sorted first. The installation slug and the timeout are left out, and so are `home` and `denied_url`, which only say where to send the user. |
| `pkg.pennant_store` | The name of the default Pennant store and the driver it resolves to, for instance `platform-authorizer:platform-authorizer`. `none` when Pennant is not installed. |
| `pkg.manifest` | The sha256 of the stored manifest token, or `missing`. |
| `pkg.manifest_state` | The result of verifying the stored manifest: `valid`, `missing`, `unreadable` (the table cannot be read) or one of the refusal codes in [Troubleshooting](troubleshooting.md#reasons), for instance `bad_signature`. |
| `app.env` | The application environment. |
| `app.debug` | `true` or `false`. |

Verifying the manifest for the report is the same check as on any read, so a refused manifest also dispatches the `AssertionRejected` event.

## Facts of your application

An application can add facts of its own, for instance the hash of a file the licence depends on. Write a class that implements `PlinCode\PlatformAuthorizer\Reports\ProvidesReportFacts`, which has one method, `facts(): array`, returning a map of keys to strings.

```php
// app/Reports/ShopFacts.php
namespace App\Reports;

use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use PlinCode\PlatformAuthorizer\Reports\ProvidesReportFacts;

final class ShopFacts implements ProvidesReportFacts
{
    public function __construct(private readonly Application $app) {}

    public function facts(): array
    {
        return [
            // A hash of the file that enforces the licence.
            'shop.licence_gate' => hash_file('sha256', $this->app->path('Http/Middleware/EnsureLicensed.php')) ?: 'unreadable',
            // A count, never the people.
            'shop.users' => (string) User::count(),
            'shop.queue' => (string) $this->app['config']->get('queue.default'),
        ];
    }
}
```

List the class in `config/platform-authorizer.php`:

```php
'report' => [
    'facts' => [
        App\Reports\ShopFacts::class,
    ],
],
```

The class is resolved from the container each time a report is built, so it can take dependencies in its constructor. A class that cannot be resolved, does not implement the interface or throws is skipped with a warning, and the other classes are still asked.

### Rules for the facts

* A key matches `^[a-z0-9][a-z0-9._-]{0,63}$`: lower case letters, digits, dots, underscores and hyphens, starting with a letter or a digit, at most 64 characters.
* A key may not start with `pkg.`, which belongs to the package. A key the package already reports (`app.env`, `app.debug`) is not replaced either.
* A value is a string of at most 256 bytes, valid UTF-8.
* A report holds at most 64 facts and 8 KB of payload. The facts of the package come first, then yours in the order of the classes, so when there is no room left the facts of the application are the ones dropped.

A fact that breaks a rule is dropped with a warning that names its key and a reason (never its value), and the report is sent without it.

### No personal data

A report must never carry personal data: no names, emails, phone numbers, addresses, tokens, identifiers of people or contents of customer records. Send hashes, counts, versions and booleans only. The facts leave the installation in clear text inside a signed token, and the vendor stores them and compares them without interpreting them. The same rule is in the docblock of the interface. The package takes no responsibility for what a class of yours returns.

## Scheduling

The package schedules `platform-authorizer:report` itself, every hour at minute 30 (without overlapping runs), half an hour after the synchronisation of the flags. All you need is the Laravel scheduler running, the same as for `platform-authorizer:sync-flags` (see [Feature flags](feature-flags.md#keep-flags-in-sync)).

Run it by hand whenever you want to send a report at once:

```bash
php artisan platform-authorizer:report
```

## Dry run

```bash
php artisan platform-authorizer:report --dry-run
```

Prints the facts as a table and the size of the payload, and sends nothing. It does not need the key to be enrolled, but it generates the key pair if there is none yet, because `pkg.report_key` is one of the facts. Use it to check what your own classes return before deploying them.

## When it fails

The command exits with 0 when the authorizer answers 204 and with 1 in every other case. It never throws, and a failed report does not affect the application: the next one goes out an hour later, and nothing is retried. It prints a short line and logs a warning with the `endpoint` (`reports.write`) and the `status`, never the body.

| Log message | Context | Meaning |
| --- | --- | --- |
| `Platform authorizer report key not enrolled` | `endpoint` | The key pair has not been enrolled yet, or was forgotten. Nothing was sent. The key is enrolled the next time the vendor opens the platform panel. |
| `Platform authorizer did not accept the report key` | `endpoint`, `status` | 409 (the authorizer holds no report key for this installation) or 401 (the signature does not verify with the key it holds). The key is marked as not enrolled and enrolled again at the next authorized visit. |
| `Platform authorizer unreachable` | `endpoint` | No answer within `timeout`. |
| `Platform authorizer unavailable` | `endpoint`, `status` | The authorizer answered 400 (it found the report malformed, or `sent_at` more than 15 minutes away from its own clock), 429 (rate limited), a 5xx or a redirect. |
| `Platform authorizer does not know this installation` | `endpoint`, `status` | 404. Check `PLATFORM_INSTALLATION` and `product`, and that the vendor registered the installation. |
| `Platform authorizer answered unexpectedly` | `endpoint`, `status` | Any other answer, a 200 for instance. Only 204 is accepted. |
| `Platform authorizer configuration is invalid` | `setting` | A value in `config/platform-authorizer.php` is not usable. Logged as an error, and nothing is sent. |
| `Platform authorizer report fact dropped` | `key`, `reason` | A fact of the application was left out. The reason is `reserved` (starts with `pkg.`), `key` (not a valid key), `duplicate` (the key is already in the report), `value` (not a string, longer than 256 bytes or not UTF-8), `overflow` (more than 64 facts) or `size` (the payload would pass 8 KB). |
| `Platform authorizer report fact unavailable` | `fact`, `exception` or `reason` | A fact of the package could not be computed and reads `unavailable`. |
| `Platform authorizer report facts provider skipped` | `provider`, `reason` | A class in `report.facts` was left out: `unresolvable`, `not_a_provider`, `failed` (it threw, `exception` names the class of the exception) or `invalid` (an entry that is not a class name, or a `facts` setting that is not a list). |
| `Platform authorizer report failed` | `endpoint`, `exception` | Something unforeseen stopped the command. Report it as a bug. |

The enrolment of the key logs under the endpoint `report_key.write`: `Platform authorizer refused the report key` (401 or 403, `status`), `Platform authorizer unavailable`, `Platform authorizer unreachable`, `Platform authorizer answered unexpectedly` and `Platform authorizer report key enrolment failed` (`exception`, something unforeseen, for instance the `report_keys` table is missing: run the migration). The same messages are listed with the others in [Troubleshooting](troubleshooting.md).
