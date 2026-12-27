# OD-20261227 — Identity migration and recovery channel

Owner decisions recorded on 2026-12-27 (Asia/Aden), resolving the two open decisions identified in the completion-gap audit (GAP-002 / GAP-001).

## Approved migration rule

The owner selected:

> الإبقاء على دخول البريد مؤقتاً للحسابات القديمة فقط، وإلزامها بتعيين اسم مستخدم فريد عند أول دخول ناجح (موصى به)

Legacy accounts that currently rely on email may use email sign-in temporarily and must choose a unique username on their first successful login. New accounts must not use the legacy email-login exception. The transition must preserve the existing account ID, roles, wallet, purchased vouchers, and all financial and audit history. The first-login transition must not grant access beyond the account's existing authorization or bypass mandatory privileged MFA. The email-login exception ends for the account once the username has been set. No automatic account linking, role conversion, deletion, or retroactive financial changes are approved.

## Approved recovery channels

The owner selected the following proposal:

> في GAP-001، هل تعتمد استرداد الحساب عبر بريد سبق التحقق منه باستخدام SMTP يضبطه المدير، وعند غياب البريد الموثق عبر مراجعة إدارية لإثبات الملكية، دون OTP للهاتف أو خدمات مدفوعة؟
>
> نعم، أعتمد هذه الطريقة

Recovery through email is permitted only for a previously verified email address, using SMTP configured by the authorized administrator. Accounts without a verified email require authorized administrative review of proof of ownership; no telephone OTP and no paid delivery service are approved. A review outcome alone is not proof of ownership. Preserve anti-enumeration, single-use expiry, rate limits, protected secrets and immediate revocation of existing sessions on successful recovery.

## Scope and delivery status

These decisions resolve the migration and recovery-channel questions, not production acceptance. They do not supersede the existing customer access authorization or permit additional financial, agent, or network capabilities. Implementation requires a staged schema/API/UI migration, explicit tests of legacy and new accounts, an actual configured mail delivery path and a controlled administrative recovery workflow. Field delivery and production qualification remain separately gated.

## GAP-002 — staged implementation

The first slice adds a nullable unique username, username sign-in, and a legacy sign-in assignment flow. The transition gate (`wifi_roam.require_username_transition`) is deliberately disabled in source configuration: existing accounts retain their current email login until all account-creation paths are migrated, mandatory MFA and legacy transition compatibility are verified in CI, and the complete rollout is approved. With the gate enabled, legacy users must satisfy authentication (including privileged MFA enrollment/verification) and select an available username before receiving a normal API token. Previous sessions and password reset tokens are revoked; account identity and relations are retained.

Remaining: migrate customer registration, administrative account creation and bootstrap; email/phone rules and verification; unified sign-in routing and full rollout checks. GAP-001 recovery delivery and administrative review remain open. No production activation or completion claim.


### GAP-002 — account creation integration

Customer registration and super-administrator account creation now accept a normalized unique username (3–64 ASCII letters/digits, dots, hyphens or underscores, beginning with a letter or digit). The web forms require it, and the API requires it when the existing rollout gate is enabled. A supplied username immediately becomes the only supported login identifier for that account. Duplicate usernames are rejected across roles, including database uniqueness conflicts; wallet and role creation remain transactional. The temporary API compatibility for omitted usernames stays in place only while the rollout gate is disabled. Existing email requirements, privileged account authorization and customer wallet behavior are unchanged.

Remaining rollout prerequisites: bootstrap username configuration, optional email with verification, required unique normalized phone, terms consent, password policy, routing and acceptance tests. Do not enable the rollout gate yet.
