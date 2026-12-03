# Hosted pilot

Sell prepaid mailbox credits to the IT company that operates the workspace.
Its administrators buy packs in Billing and its operators use the shared
workspace balance when migrating mail for clients. Clients still connect via
the existing recipient invitation. A subscription can later fund the same
balance with periodic credit grants.

Self-hosting is the default. Use the normal administrator command and run
migrations without a Stripe account or a credit balance.

## Provision a pilot workspace

Use one fresh installation per IT company. Operator accounts, mailbox
connections, provider settings, and migration history belong to the entire
installation. Allocate a separate origin, application key, database, storage,
queue and transfer runtime per company. Use a dedicated VM or an equivalent
network and process isolation boundary. For any installation exposed to
customers, enforce network egress rules that deny access to host, private,
link-local and cloud metadata services, and keep mail and OAuth traffic on
the approved outbound paths. Keep company-specific SMTP and OAuth credentials
in that company's installation.

Configure HTTPS and secure session cookies, then apply the application
migrations to the new installation. After setting `MIGRATOR_HOSTED=true`, run:

```sh
php artisan migrator:hosted-invite manager@example.com
```

Share the displayed registration page and one-time code privately with that
email recipient. The code expires in 24 hours, and rerunning the command
replaces it. Enrollment creates the first workspace administrator, who can add
team members from Settings. The hosting operator provisions the workspace and
sends the invitation. The pilot has no public provisioning service.

## Configure sandbox Checkout

Create a one-time Stripe Price for a pack and choose how many mailbox credits
it represents. Use a Stripe sandbox and put secrets in the hosting secret
store. Inject the following values into the application and worker processes.

| Setting | Value |
| --- | --- |
| `MIGRATOR_HOSTED` | `true` |
| `MIGRATOR_STRIPE_LIVE` | `false` for the sandbox |
| `MIGRATOR_STRIPE_KEY` | Restricted Stripe key with Checkout Session write, Payment Intent read and Charge read access |
| `MIGRATOR_STRIPE_WEBHOOK_SECRET` | Signing secret for the workspace's sandbox event destination |
| `MIGRATOR_STRIPE_CREDIT_PRICE` | One-time Price ID for one pack |
| `MIGRATOR_CREDITS_PER_PACK` | Number of credits in a pack |

Register the workspace's HTTPS `/billing/stripe/webhook` destination in
Stripe, with API version `2026-11-18.endive`, snapshot events and the following event types:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `charge.refunded`
- `charge.dispute.created`
- `radar.early_fraud_warning.created`

Buy a pack as a workspace administrator, check that the signed webhook grants
the correct balance, and complete a disposable mailbox migration. Replay the
payment event to verify that it grants credits only once. A real sandbox
purchase is required to verify your Stripe configuration. See
[Stripe Checkout fulfillment](https://docs.stripe.com/checkout/fulfillment).

The worker uses one credit when it claims the first approved copy. Preflight
is free. Retries, resume, verification and follow-up for that migration use
the same credit. Deleting a migration preserves the credit debit. A refund
(including a partial refund), dispute or early fraud warning places the whole
pack on hold, including when the event arrives before payment confirmation.
Previously claimed copies can finish. Review held packs in Stripe and
reconcile them before reissuing credits. Set the refund policy before charging
customers. See [Stripe Tax setup](https://docs.stripe.com/tax/set-up) for tax
registration and collection before enabling live payments.

## Move beyond the pilot

For a broader launch, put verified public signup, account recovery, workspace
provisioning and billing-event routing in a central service. Keep the
customer-specific migration runtime behind that boundary. Add subscription
billing if customers need recurring credits, and enable production billing
after the sandbox purchase and worker flow pass on the deployed infrastructure.
