# BRIAPI payments

Implemented profiles: **SNAP BRIVA Web Service v1.0** (bank-hosted bills) and
**QRIS MPM Dynamic v1.1**. BRIVA Online and the legacy `/v1/briva` API are different
products and are not used here.

Official specifications used:

- [SNAP authentication and signatures](https://developers.bri.co.id/id/snap-bi/apidocs-oauth-snap-bi)
- [BRIVA Web Service](https://developers.bri.co.id/id/snap-bi/apidocs-virtual-account-briva-ws-snap-bi)
- [BRIVA payment notification](https://developers.bri.co.id/en/snap-bi/apidocs-virtual-account-notification-payment-push-notif)
- [QRIS v1.1 generation and inquiry](https://developers.bri.co.id/id/snap-bi/qris-merchant-presented-mode-mpm-dinamis-v1.1)
- [QRIS notification](https://developers.bri.co.id/id/docs/qris-merchant-presented-mode-mpm-dinamis-notification)

## Configure sandbox

Run the new migration with `php artisan migrate`. It adds persistent payment
reference and outbound request sequences. Do not reset these tables on an active
merchant account: identifiers must not be recycled.

Copy the BRI variables from `.env.example` into the deployment's environment.
Set `BRI_CLIENT_ID`, `BRI_CLIENT_SECRET`, `BRI_PARTNER_ID`, and the `BRI_CHANNEL_ID`
assigned to this integration. The default base URL points to BRI's sandbox.
The production URL must be supplied by BRI during onboarding.

Set `BRI_PRIVATE_KEY_PATH` to a readable RSA 2048 private PEM file outside the
public web directory. Register the corresponding public key in BRI's SNAP key
settings. Keep the private key out of version control.

BRIVA requires the five-digit corporate code in `BRI_BRIVA_SERVICE_ID`.
Customer codes are allocated from a persistent sequence and padded to ten digits;
the buyer sees a 15-digit BRIVA number. Confirm this customer-code allocation and
closed, exact-amount, single-payment billing with BRI for your corporate code.
The bank request preserves SNAP's three leading spaces in `partnerServiceId`
and `virtualAccountNo`. The buyer-facing instruction omits those spaces.

QRIS requires `BRI_QRIS_MERCHANT_ID` and `BRI_QRIS_TERMINAL_ID`.

Incoming callback authentication has separate settings. Agree their values with
BRI; do not assume they equal the outbound credentials:

- `BRI_CALLBACK_CLIENT_ID`: client key used by BRI when requesting a merchant token.
- `BRI_CALLBACK_PUBLIC_KEY_PATH`: public PEM key used to verify that token request.
- `BRI_CALLBACK_CLIENT_SECRET`: HMAC secret for incoming notifications.
- `BRI_CALLBACK_PARTNER_ID`: expected incoming `X-PARTNER-ID`.

Use a persistent, shared cache such as database or Redis for callback tokens
across application workers. Tokens last 15 minutes. Signed request timestamps
are accepted within five minutes; synchronize server clocks. The application
verifies the signature against the actual public URL path, including `/api`.
Do not rewrite that path at a proxy without preserving the signature contract.

Register these **full HTTPS URLs** with BRI, replacing the hostname:

| Purpose | Method | Path |
| --- | --- | --- |
| Merchant token | POST | `/api/webhooks/bri/snap/v1.0/access-token/b2b` |
| BRIVA push notification | POST | `/api/webhooks/bri/snap/v1.0/transfer-va/notify-payment-intrabank` |
| QRIS notification | POST | `/api/webhooks/bri/v1.0/qr-dynamic/qr-mpm-notify` |

BRI must sign the exact registered path. These routes are provider-authenticated
and do not use the buyer's JWT. The token endpoint takes JSON
`{"grantType":"client_credentials"}` and RSA SHA256 headers. Notifications use
the issued bearer token and SNAP HMAC SHA512 body signatures. BRI's QRIS public
notification page contains conflicting HMAC/RSA descriptions and an additional
form-token example: confirm the SNAP token/HMAC contract and registered URLs
with BRI during sandbox certification. Do not weaken signature verification to
accept both interpretations automatically.

Once the credentials and callback URLs are provisioned, select BRI:

```dotenv
PAYMENT_QRIS_PROVIDER=bri
PAYMENT_QRIS_ENABLED=true
PAYMENT_BRI_VA_PROVIDER=bri
PAYMENT_BRI_VA_ENABLED=true
```

Configure the informational fee fields according to your merchant agreement
(`PAYMENT_QRIS_FEE_PERCENT`, `PAYMENT_BRI_VA_FEE_FLAT`). These do not add fees to
the order total. Rebuild Laravel configuration with `php artisan config:cache`
and restart long-lived workers after changing credentials or provider settings.
The repository defaults select BRI for both QRIS and BRIVA. Complete the BRI
credentials before accepting payments. Xendit remains available as an explicit
provider override. Existing payments retain their original provider.

## Checkout and confirmation

The frontend continues using `GET /api/payment-methods`,
`POST /api/orders/{orderNumber}/payments`, and
`GET /api/orders/{orderNumber}/payments`. Method codes remain `bri_va` and `qris`.
Read the provider and payment instructions from the response. No bank credentials
belong in the frontend.

BRIVA calls BRI's create-VA endpoint with an expiry no later than the order hold.
Switching away requests deletion at BRI. QRIS calls the v1.1 generate endpoint;
that documented product has no cancellation or per-request expiry field. The
local instruction expires with the order, but the bank's QR lifetime must be
confirmed in onboarding. Late payments after order release are flagged for refund
and do not issue tickets.

Only paid notifications with matching BRI reference, IDR currency (QRIS), and
exact amount issue tickets. BRIVA's paid amount is the required
`additionalInfo.paymentAmount` field. Repeated callbacks are idempotent; a bank
transaction identifier cannot settle different merchant payments. Settlement
locks the order and payment and commits ticket creation in the same transaction.
Verified callbacks are retained in the existing webhook audit trail and can be
replayed by an administrator. Optional legacy `passApp` credentials are removed
before audit storage.

Connection failures, server errors, malformed responses, and mismatched creation
instructions can leave an uncertain bank result. Such attempts stay pending and
block creating another charge for the order until reconciled. Do not instruct
the buyer to repeatedly retry a 502. A valid matching notification can settle an
uncertain attempt. Never automatically retry a bank create request.

## Inquiry and reconciliation

```sh
php artisan payments:bri-inquire ORD...-ABC123
```

For QRIS, this queries the original bank reference and settles only a successful
response with the matching paid amount. It records the inquiry in the audit trail.
For BRIVA, it queries the VA paid flag. That response does not include the actual
paid amount, so a paid flag alone never issues tickets: obtain the push
notification or reconcile against the BRI payment report/account statement.
BRIVA report import is not implemented. If QR creation timed out before returning
a bank reference, reconcile with BRI using the persisted partner reference.
Inquiry does not run automatically on buyer polling or a schedule.

## Verification before enabling production

Automated tests use SQLite in memory, ephemeral RSA keys, and fake HTTP responses.
They verify authentication, signed request bodies, VA creation/deletion, QR
generation, exact amounts, duplicate notifications, token expiry, late payments,
inquiry, and uncertain creation responses. They do not contact BRI.

Complete BRI sandbox/UAT for both products, including callback token provisioning,
signature path/canonicalization, exact billing, expiration, duplicate delivery,
and failed network responses. Credentials, account activation, bank certification,
and real transaction confirmation remain deployment prerequisites.
