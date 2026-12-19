# Requirements — Wi-Fi Roam

## Phase 01, Step 01.1 — Product vision and Internet path (A04)

**Document purpose:** define the service at the product-requirement level, not an implementation, RouterOS configuration or deployment. This is the first portion of Phase 01 requirements documentation. Source authority: [Technical Specification v2.0](reference/Wi-Fi-Roam-Technical-Specification-v2.0.txt), sections 0.1–0.3, 06, 11.1 and 14 (A04); [Master Roadmap v2.0](reference/Wi-Fi-Roam-Master-Development-Roadmap-v2.0.txt), Step 01.1 and Appendix E (VT-A04). The owner-supplied English Step-01--01.01.txt and phase overview explain the authorized scope. No additional requirement IDs are assigned until 01.10/01.11.

### Product vision

Wi-Fi Roam | تجوال واي فاي allows a person to purchase a single unified Internet voucher and use its remaining entitlement across participating independent Wi-Fi hotspot networks. A participating operator can retain its own upstream Internet connection, infrastructure, customers, local paid vouchers and free credits. Wi-Fi Roam adds a shared voucher service; it does not replace existing local services or require a migration of local balances.

The voucher carries **one central entitlement**: the approved package's remaining data allowance (upload plus download, measured in integer bytes), remaining connected time when applicable, and calendar validity when applicable. The same remaining entitlement applies as the user changes networks; no fresh allowance, connection-time reset or validity restart occurs just by moving to a different network. Calendar validity begins exactly once on first verified successful use (not on purchase, issue or failed login); connected time is distinct from elapsed calendar validity. Direct use of a valid voucher must not require registration, a hidden customer account, or an obligatory phone/email; an account is optional (corrected A13).

The initial roaming service means a **new authentication on another eligible hotspot after safe closure/reconciliation of the prior grant**. It does not promise seamless Layer 2 roaming, continuous IP sessions or automatic Wi-Fi association. At most one active or unresolved voucher grant may exist globally; unresolved quota is not newly spendable by assuming that a lost connection ended the session. New unified admissions fail closed when verification is unavailable; already established sessions remain bounded by verified local limits. Local voucher service must remain independent.

Central authorization decides if the voucher is eligible and has entitlement, accounting accepts and attributes verified consumption to the actual serving network, and the shared balance is updated centrally. Partner usage and settlement are based on accepted service usage under approved terms; this step neither chooses commercial amounts nor implements accounting/finance.

### Logical service-flow diagram — separate data and control planes

The diagram represents **one participating network at a time**, repeated independently for A, B, C and D. The client is associated with its current local hotspot. Solid arrows show ordinary subscriber IP traffic and its return path; dotted arrows show control/accounting only, not subscriber traffic. The cloud is **not** a subscriber Internet gateway.

```mermaid
flowchart LR
    CLIENT["Subscriber device"]
    ROUTER["Local MikroTik hotspot / router"]
    ISP["That network's local ISP / WAN"]
    NET["Public Internet"]
    VPN["Private secure VPN control transport"]
    RADIUS["Cloud FreeRADIUS"]
    ROAM["Wi-Fi Roam central authorization / accounting / shared entitlement"]
    CLIENT <-->|Subscriber IP traffic| ROUTER
    ROUTER <-->|Local Internet egress| ISP
    ISP <-->|Internet traffic| NET
    ROUTER -.->|Authorization request and accounting reports| VPN
    VPN -.->|Control traffic only| RADIUS
    RADIUS -.->|Trusted AAA and usage input| ROAM
    ROAM -.->|Authorization decision and bounded grant or reject| RADIUS
    RADIUS -.->|Control response only| VPN
    VPN -.->|Decision and local enforcement control| ROUTER
```

Text equivalent for clients that do not render Mermaid:

- **Subscriber data:** device ↔ local MikroTik hotspot/router ↔ that network's own WAN/ISP ↔ public Internet.
- **Cloud control:** local router ↔ approved secure VPN transport ↔ FreeRADIUS ↔ Wi-Fi Roam central authorization/accounting. The central decision returns to the serving router, which enforces the approved local grant or denies admission.
- **Isolation:** only appropriate control destinations use the secure transport; never redirect a site's default Internet route or user Internet packets through the cloud. Existing local vouchers, local ISP connections, WAN policies and ordinary network operations are not redirected or replaced.

This is a conceptual path consistent with the approved architecture. Specific RouterOS v6/v7 configuration, VPN implementation/compatible alternative, RADIUS attributes, trusted device identity and admission/enforcement criteria must be validated in their designated phases. No actual router or routing configuration is changed here.

### Reference use case — one 10 GB voucher, four network contexts

Illustrative requirement fixture, not telemetry or a completed test. Use decimal GB: 1 GB = 1,000,000,000 bytes. Assume a single purchased 10 GB voucher, eligible participating contexts A–D, sufficient configured connected time, unexpired validity, verified successful initial admission, and a safely closed/reconciled previous grant before each new admission. Only normalized accepted upload plus download counts; no duplicate raw report is assumed to be consumption.

| Event / network | Balance before (GB) | Accepted usage (GB) | Accepted usage (bytes) | Confirmed remaining (GB) | Expected outcome |
| --- | ---: | ---: | ---: | ---: | --- |
| Purchase / not yet used | 10 | 0 | 0 | 10 | No activation on purchase |
| A | 10 | 3 | 3000000000 | 7 | Grant bounded access; use 3 GB; verified close/reconcile |
| B | 7 | 2 | 2000000000 | 5 | Re-authenticate with same voucher; use 2 GB; verified close/reconcile |
| C | 5 | 5 | 5000000000 | 0 | Re-authenticate; exhaust the remaining data; enforce the limit and confirm closure/reconciliation |
| D | 0 | 0 | 0 | 0 | Reject admission; no grant, usage or service credit |

Total accepted consumption = 3 + 2 + 5 = 10 GB = 10,000,000,000 bytes, attributed respectively to A, B and C. D contributes 0 bytes. Central confirmed remaining = initial 10 GB minus accepted 10 GB = **0 GB**. It is one shared balance, **not** 10 GB per network. At C, when the data limit is reached, the applicable active-session limit must be enforced. On D, exhausted data is sufficient for rejection even if time or calendar validity would otherwise permit entry.

For any time-limited or combined package, each reconciled accepted connected duration reduces the same centrally tracked connected-time entitlement; validity is evaluated against the one first-use activation, independent of network switches. This example intentionally does not assign unapproved time limits, speeds, expiry intervals, tariffs or partner amounts. If any limit (data/time/validity) is exhausted, applicable new admissions are denied. The expected results assume reliable evidence; loss or uncertainty must not be interpreted as verified closure or usage.

### Step acceptance and follow-on evidence

| Focused requirement review for 01.1 | Expected evidence for this documentation step |
| --- | --- |
| Single shared entitlement | Demonstrable arithmetic of the table: 10 → 7 → 5 → 0 GB; sequential reconciled grants; D rejected at zero. Data counted in decimal bytes, connected time and calendar validity remain separate. |
| A04: local Internet egress | Diagram and text contain local device/router/ISP/Internet path; cloud links are for authorization/accounting only, no cloud subscriber egress/default-route replacement. |
| Approved use/coexistence | Optional account, normal independent local vouchers, re-authentication only after verified prior grant resolution, no claim of seamless roaming. |
| Evidence limits | Requirements/document review only. VT-A04 real routing evidence remains pending for Steps 04.7, 15.6, 26.6 and 28.5 as applicable; the 3+2+5 GB and fourth denial context must be evaluated in the relevant software/protocol tests and field qualification (especially 28.1). If independent networks or D are unavailable, record the gap; an isolated topology demonstrates logical behavior only, not a physical pass. |

No implementation, field evidence, release or later Phase 01 requirement is delivered by this section. See [project status](../PROJECT_STATUS.md) and [decision/delegation record](DECISIONS.md) for actual verification and owner authorization. [Task #12](https://github.com/bingattban/WiFiRoam/issues/12) and [PR #13](https://github.com/bingattban/WiFiRoam/pull/13) link the actual scope and verification evidence.
