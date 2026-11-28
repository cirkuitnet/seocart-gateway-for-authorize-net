# Authorize.Net webhook deliveries

The two bodies here are the deliveries the conformance suite reads and the unit tests sign. They
are written by hand from the payloads Authorize.Net documents for its webhooks
(https://developer.authorize.net/api/reference/features/webhooks.html), with made-up ids; neither
was captured from a delivery, as the development site has no address Authorize.Net can reach.

- `authorization-created.json`: `net.authorize.payment.authorization.created`, an approved
  authorization of 20.00 dollars, which the gateway reads as a result naming the payment by its
  transaction id.
- `customer-created.json`: `net.authorize.customer.created`, which the gateway ignores as
  `unhandled_type`.

The tests sign each body as Authorize.Net does: `X-ANET-Signature: sha512=` and the upper-case
hexadecimal HMAC-SHA512 of the raw body under the account's Signature Key, the key used as the
text the merchant copies (`tests/Support/TestDeliveries.php`); the suite signs them again with its
own published secret when it records them.

What waits for the first real deliveries, from a sandbox webhook pointed at an address whose raw
requests can be read: the header's name and case; `sha512=` with upper-case digits; the key used
as text rather than as the bytes its digits stand for; `eventDate` unchanged when a delivery is
sent again, and how often it is; the event names; the fields of each event's payload, among them
`authAmount`, which the gateway reads from an authorization's event and the Fraud Detection
Suite's only (a capture's event is ignored, naming its payment, whatever amount it carries);
whether a payload carries `invoiceNumber` or `merchantReferenceId`. To replace a fixture with a
real delivery, keep its body byte for byte under the same name: no code changes. Until then a wrong
guess about the key's form or the header's case would reject every real delivery while every test
passes.
