# webchemistry/emails

Sends emails through Mailgun, Amazon SES or Elastic Email and keeps track of who may still get them: unsubscriptions per section and category, bounces, spam complaints and inactivity.

- PHP 8.5+, MySQL 8, MariaDB or SQLite
- Doctrine DBAL 3.6+ or 4
- Bridges for Symfony and Nette

## Installation

```
composer require webchemistry/emails
```

The packages of the individual providers are optional, see `suggest` in `composer.json`.

### Database

The library writes to its tables through plain SQL and ships their mapping as entity traits. Add an entity for each and let Doctrine generate the migration:

```php
use Doctrine\ORM\Mapping as ORM;
use WebChemistry\Emails\Entity\EmailSubscriptionEntity;

#[ORM\Entity]
#[ORM\Table(name: self::TableName)]
class EmailSubscription
{

	use EmailSubscriptionEntity;

}
```

The columns are readable as properties, such as `$subscription->section`.

| Trait | Needed for |
| --- | --- |
| `Entity\EmailSubscriptionEntity` | always |
| `Entity\EmailSuspensionEntity` | always |
| `Entity\EmailBounceCounterEntity` | always |
| `Entity\EmailInactivityCounterEntity` | `InactivityPlugin` |
| `Plugin\LastSent\EmailLastSentEntity` | `LastSentPlugin` |

Use a case-insensitive collation for the `email` columns (the default in MySQL and MariaDB). With a binary one, and in SQLite, `Jan@example.com` and `jan@example.com` are two recipients, and unsubscribing one does not unsubscribe the other.

### Symfony

```yaml
emails:
    encoder:
        secret: '%env(EMAILS_SECRET)%' # bin/console email:generate-secret
    subscription:
        base_url: 'https://example.com/emails/subscription'
    adapter:
        transactional: App\Email\MailgunAdapter # service id
    soft_bounce:
        limit: 3
    sections:
        notifications:
            categories: [article, comment]
            unsubscribe_all_categories: false
        newsletter:
            configs:
                - { class: WebChemistry\Emails\Plugin\Inactivity\InactivityConfig, arguments: [60] }

services:
    WebChemistry\Emails\Plugin\Inactivity\InactivityPlugin:
        autowire: true
        autoconfigure: true
```

Without `subscription.base_url` (or a `SubscribeLinkGenerator` of your own) messages carry no `List-Unsubscribe` header. Without an adapter every attempt to send throws.

### Nette

```neon
extensions:
	emails: WebChemistry\Emails\Bridge\Nette\EmailsExtension

emails:
	encoder:
		secret: %emails.secret%
	subscription:
		destination: Front:Emails:subscription
	sections:
		- name: notifications
		  categories: [article, comment]
		  unsubscribeAllCategories: false
		- name: newsletter
		  configs:
			- WebChemistry\Emails\Plugin\Inactivity\InactivityConfig(60)

services:
	- WebChemistry\Emails\Mailer\ManagedMailer
	- WebChemistry\Emails\Adapter\MailgunAdapter(%mailgun.key%, 'mg.example.com')
```

The extension registers no mailer and no adapter, and plugins need a PSR-14 event dispatcher that knows them as subscribers.

## Sending

```php
$message = (new HtmlMessage('<p>Hello</p>', 'Subject', new EmailAccount('noreply@example.com', 'Example')))
	->withText('Hello')
	->withReplyTo(new EmailAccount('support@example.com'))
	->withAttachment(new EmailAttachment('invoice.pdf', $bytes, 'application/pdf'));

$mailer->send([new EmailAccount('jan@example.com', 'Jan')], $message, 'notifications', 'article');
```

The plain text version is optional. It travels in the same email as the html one and the recipient's client picks which to show.

`ManagedMailer` leaves out recipients who are unsubscribed or suspended. Every recipient gets a message of their own and sees no other address.

| Adapter | Message | Notes |
| --- | --- | --- |
| `MailgunAdapter` | `HtmlMessage` | Batches of 1000 recipients. The type of an attachment is guessed from its extension. |
| `AmazonAdapter` | `HtmlMessage` | One request per recipient. |
| `ElasticEmailAdapter` | `TemplateMessage` | Does not send the unsubscribe link of the library. |
| `MailerliteAdapter` | - | Only manages subscribers through `operate()`. |
| `FileAdapter`, `InMemoryAdapter` | any | For development and tests. |

When the provider refuses a message or cannot be reached, every adapter throws `MailerException` with the original error in `getPrevious()`. Two exceptions extend it:

- `HttpClientException` from Elastic Email and MailerLite has the status code of the response.
- `PartialDeliveryException` means that Amazon SES refused only some recipients, or MailerLite only some accounts, and the rest went through. Its `$failures` holds the errors by address. Retry only those: sending to the original list again would send duplicates.

### Sections and categories

A message is always sent under a section, optionally under one of its categories. Unsubscribing from a section covers all its categories. The `essential` section always exists, cannot be unsubscribed from and is stopped only by a hard bounce.

By default the link in a message of one category unsubscribes from the whole section. Turn `unsubscribe_all_categories` off to unsubscribe from that category only.

## Unsubscribing

The page behind the links gets them as they are:

```php
$manager->processDecodedSubscribeValue($linkGenerator->load($currentUrl));
```

- Mailbox providers send a `POST` to it when the user clicks their unsubscribe button (RFC 8058), so it must accept `POST` without a CSRF token.
- Change nothing on `GET`, only show a button: security scanners open links in emails.
- Invalid links, and links to a section or a category that no longer exists, are ignored.

For a page with a checkbox per category:

```php
$map = $manager->createSectionSubscriptionMap('notifications', $email);

$map->get(); // ['article' => true, 'comment' => false]
$map->set(['article' => false]); // a missing category keeps its state
$map->set([]); // unsubscribes from the whole section
```

### Events

Listen to them to keep another system in step, such as the subscribers in MailerLite.

| Event | When |
| --- | --- |
| `EmailUnsubscribedEvent` | A recipient left a category, or the whole section when the category is global. |
| `InactiveEmailsEvent` | Recipients were unsubscribed from a section for inactivity. |
| `EmailResubscribedEvent` | A recipient returned to a section. |
| `EmailSuspendedEvent` | Addresses were suspended after a bounce or a spam complaint; `$type` is the reason. |

## Webhooks

```php
$result = (new MailgunWebhookProcessor($signingKey))->process(
	$manager,
	new WebhookRequest($request->getMethod(), $request->getContent()),
	'notifications', // for messages that do not say their section
);
```

Map the result to a status code: `Success` 200, `BadRequest` 400, `InvalidSignature` 403, `MethodNotAllowed` 405.

Turn on these events in Mailgun: `permanent_fail`, `complained`, `unsubscribed`, `delivered`, `opened` and `clicked`. Only soft bounces in a row count towards the limit, and any of the last three breaks the row.

A click counts as an open, so recipients who block images do not look inactive. Mailgun reports clicks only with click tracking turned on for the domain, which rewrites the links in all your messages.

The signature is verified, but its age and repeated use are not. For the other providers call the methods of `EmailManager` yourself.

## Plugins

- `InactivityPlugin` with `InactivityConfig(60)` on a section unsubscribes a recipient who neither opened nor clicked any of more than 60 messages in a row. **It needs open events.** Only the Mailgun webhook reports them; with another provider call `EmailManager::emailOpened()`, or everybody ends up unsubscribed.
- `LastSentPlugin` with `LastSentConfig('8 hours')` on a section skips a recipient who got a message of that section in the last 8 hours. Call `EmailManager::cleanup()` periodically to delete old records.

### Re-engagement

A series of messages, also called a winback, that tries to bring an inactive recipient back before they are unsubscribed. Each has the number of days of inactivity after which it is due, and a subject and a body of its own:

```yaml
notifications:
    configs:
        - class: WebChemistry\Emails\Plugin\Inactivity\InactivityConfig
          arguments:
              $limit: 60
              $reengagements:
                  - class: WebChemistry\Emails\Plugin\Inactivity\Reengagement
                    arguments: [14, 'We miss you', '<p>... <a href="{resubscribeLink}">Keep me subscribed</a></p>']
                  - class: WebChemistry\Emails\Plugin\Inactivity\Reengagement
                    arguments: [28, 'Shall we stop?', '<p>... <a href="{resubscribeLink}">No, keep writing</a></p>']
```

In Nette write `InactivityConfig(60, [Reengagement(14, ...), Reengagement(28, ...)])` with the full class names.

Register the sender next to `InactivityPlugin` and call `ReengagementSender::send()` once a day:

```yaml
services:
    WebChemistry\Emails\Plugin\Inactivity\ReengagementSender:
        autowire: true
    WebChemistry\Emails\Plugin\Inactivity\ReengagementMessageFactory:
        class: WebChemistry\Emails\Plugin\Inactivity\DefaultReengagementMessageFactory
        arguments:
            - !service { class: WebChemistry\Emails\EmailAccount, arguments: ['noreply@example.com', 'Example'] }
```

- **Timing.** Everybody starts with the first message and the gap runs from the one really sent: somebody inactive for 120 days gets the first one today and the second one in 14 days. Inactivity starts with the first message that was not opened, even a single one.
- **Activity.** An open, a click, the link or any change of the subscription ends the series. The next one starts from the beginning.
- **Unsubscribing.** With re-engagement messages nobody is unsubscribed before the last one was sent and 14 more days (`$graceDays`) passed, no matter how many messages they got.
- **Link.** `{resubscribeLink}` also brings back those who were unsubscribed for inactivity in the meantime. Categories the recipient turned off stay off.
- **Templates and languages.** Give only the days, `arguments: [60, [14, 28]]`, and register your own `ReengagementMessageFactory`. It gets the `Reengagement` with its days, the address, the section and the link, and returns the message.
- **Large batches.** `send(500)` sends 500 messages at most and leaves the rest for the next run.

These messages go straight to the adapter, so `LastSentPlugin` does not hold them back and they do not count towards the limit.

## Confirmation codes

```php
$code = $confirmationManager->getConfirmationCode($email, '/return/path', (string) time());

$decoded = $confirmationManager->decode($code); // null when it does not verify
$decoded?->email;
$decoded?->arguments;
```

A code never expires and can be used repeatedly. Attach the time of issue, as above, and check it when that matters.

## Upgrading from 2.0 to 2.1

If you use `InactivityPlugin`, add the new columns before deploying:

```sql
ALTER TABLE email_inactivity_counters
	ADD inactive_since DATETIME DEFAULT NULL,
	ADD reengagement_days INT DEFAULT 0 NOT NULL,
	ADD reengagement_at DATETIME DEFAULT NULL;
```

Nothing recorded so far says since when a recipient has been inactive, so for the existing counters the days start with the next message. When your application knows better, for example from the last sign-in, fill in `inactive_since` yourself.

- Clicks reported by Mailgun count as opens.
- Any unsubscription resets the inactivity counter of the section.
- A resubscribe link of a whole section keeps the categories the recipient turned off, unless they left the whole section themselves.

## Upgrading from 1.x to 2.0

Requires PHP 8.5.

**Database.** `type` is no longer a part of the primary key of `email_subscriptions`. Run this before deploying; the previous version works with the new key too:

```sql
DELETE inactive FROM email_subscriptions inactive
	JOIN email_subscriptions decided USING (email, section, category)
	WHERE inactive.type = 'inactivity' AND decided.type = 'user';

ALTER TABLE email_subscriptions DROP PRIMARY KEY, ADD PRIMARY KEY (email, section, category);
```

**Links.** Tokens are signed for a single purpose, so an unsubscribe link can no longer be turned into a confirmation code or a resubscribe link. Unsubscribe links and confirmation codes already sent keep working. Resubscribe links already sent do not.

**Removed classes**

| Class | Instead |
| --- | --- |
| `CompoundMailer`, `SelectiveMailer` | `CompoundAdapter`, `SelectiveAdapter` |
| `EmailAccountWithFields` | `SubscriberEmailAccount` |
| `EmailConfiguration`, `TokenEntity` | Nothing, the library did not use them. |

**Behaviour**

- `EmailManager` has a new method `emailDelivered()`; add it to your own implementations.
- `AmazonAdapter` sends one request per recipient instead of one message to all of them, sends attachments and needs `aws/aws-sdk-php` 3.342.20 or newer.
- Adapters throw `MailerException` instead of the exceptions of the Mailgun, AWS and Symfony clients.
- `MailerliteAdapter` reports accounts refused inside a batch, and a failed batch does not stop the next ones.
- `SelectiveAdapter` also picks an adapter by the section of the message.
- `SectionSubscriptionMap::set()` keeps the state of missing categories and throws for unknown ones.
- `EmailResubscribedEvent` is dispatched only when the recipient is really subscribed again, and also for changes made through `SectionSubscriptionMap`.
- `EmailSuspendedEvent` has the reason as its second argument.
- The entity traits have public properties instead of getters: `$entity->email` for `$entity->getEmail()`. `EmailSubscriptionEntity` and `EmailLastSentEntity` take the section, and the former also the category, in the constructor.
- The Symfony bundle validates the format of an address before the validators of the application. It used to accept anything when there were none.
