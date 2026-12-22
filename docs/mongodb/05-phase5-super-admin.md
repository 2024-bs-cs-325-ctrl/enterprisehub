# Phase 5 — Super administrator

The platform administrator manages companies (tenants), subscription plans and
backups. They never see a company's business records (orders, ledgers,
payroll); only platform data: tenants, users, sign-ins and the activity log.

## Pages and API

| Page | API (all under `/api/platform`, platform session + CSRF) |
|---|---|
| `/platform`: KPIs, MRR/ARR, charts, pending registrations | `GET /stats` |
| `/platform/companies`: search, status/plan filters, sort, pages | `GET /companies` |
| `/platform/companies/{id}`: profile, owner, usage vs limits, history, activity | `GET /companies/{id}` |
| actions on the detail page | `POST /companies/{id}/approve\|reject\|suspend\|reactivate`, `POST /companies/{id}/plan`, `DELETE /companies/{id}` |
| `/platform/plans` | `GET/POST /plans`, `PUT/DELETE /plans/{id}` |
| `/platform/users`: all companies' users | `GET /users`, `POST /users/{id}/status` |
| `/platform/activity`: filters for company, actor, event, dates, text | `GET /activity` |
| `/platform/backups` | `GET/POST /backups`, `DELETE /backups/{id}`, download `GET /platform/backups/{id}/download` |

## MongoDB techniques used

* **Company lifecycle as conditional updates.** Each transition is
  `updateOne({_id, status: {$in: allowedFrom}}, {$set: …})` inside a
  transaction, together with the activity-log entry. If a second
  administrator acted first, `matched = 0` and the request gets 409. No
  read-then-write race is possible.

  | action | from | to | reason required |
  |---|---|---|---|
  | approve | pending | active | no |
  | reject | pending | rejected | yes |
  | suspend | active | suspended | yes |
  | reactivate | suspended, rejected | active | no |

  Suspension takes effect at once: the authentication middleware re-reads the
  tenant status on every request.
* **Plan change (subscription snapshot + history).**
  * The new plan's limits are checked against live usage (active users,
    employees, active warehouses).
  * In one transaction:
    1. the open history entry is closed with
       `subscriptionHistory.$[open]` (arrayFilters `open.endDate: null`);
    2. the `subscription` snapshot is replaced;
    3. a new history entry is `$push`ed.
  * Past periods keep the price they were billed at.
* **Deleting a company** is allowed only while it is pending or rejected.
  * One transaction removes the tenant and every document carrying its
    `tenantId` from all collections, plus its counters.
  * The activity log is kept as the audit trail.
  * The collection list is read *before* the transaction starts, because
    `listCollections` is not allowed inside one.
* **Statistics.**
  * One `$facet` over `tenants` gives status counts, MRR (a Decimal128
    `$sum`), the plan mix, and registrations per month via `$dateToString`
    in the server time zone.
  * A second aggregation counts daily sign-ins from `activityLogs`.
* **Lists** (`App\Core\ListQuery`).
  * `$match` → `$facet {total: $count, rows: $sort/$skip/$limit/$lookup/$project}`:
    one round trip for both the page and the total.
  * Sort keys come from a whitelist. Every parameter must be scalar, so
    `?sort[$where]=…` or `?filter[status][$ne]=` is ignored rather than
    passed into the query.
* **Plans.**
  * Prices are Decimal128; `code` is unique (the duplicate-key error
    becomes a 422 field error).
  * A plan referenced by any subscription or history entry cannot be
    deleted, only deactivated.
* **Backups.**
  * *Full:* `mongodump --archive --gzip`, a consistent, restorable copy
    (`mongorestore --archive=FILE --gzip --drop`).
  * *One company:* every document with its `tenantId`, plus the tenant
    itself, as gzip'd canonical Extended JSON lines, so ObjectId,
    Decimal128 and dates survive.
  * Files live in `storage/backups` (outside the web root). Downloads need a
    platform session; the id must be a valid ObjectId and the file name comes
    from the database, never from the URL.

## Front end

`public/assets/js/table.js` adds reusable helpers to `EH`:

* `EH.table`: server-side paging, sorting and filtering, debounced search,
  out-of-order response protection.
* `EH.h`: DOM builder.
* `EH.prompt`: reason dialog.
* `EH.badge`, `EH.fmt`, `EH.action`.

All cells are built with `textContent`, never `innerHTML`, so stored data
cannot inject markup. Page scripts live in `public/assets/js/platform/`;
there is no inline JavaScript (CSP `script-src 'self'`).

## Tests: `php tests/api/platform_test.php http://127.0.0.1:8090` (73/73)

* Access control:
  * anonymous: 401 from the API, 302 redirect from pages;
  * company admin: 403 on the API, actions and downloads.
* CSRF required on actions.
* Every page renders without PHP notices; an unknown id gives 404.
* Statistics match the database, including MRR.
* Lists: search, filters, pagination, fallback for unknown sort keys,
  operator-injection attempts.
* Approve:
  * conditional update (approving twice → 409);
  * the owner is e-mailed;
  * sign-in is blocked before approval and works after.
* Suspend:
  * a reason is required;
  * the company's open session ends;
  * sign-in shows the reason.
* Reactivate.
* Reject, then delete:
  * every document of the company is removed and the audit trail is kept;
  * deleting an active company → 409;
  * deleting again → 404.
* Plans:
  * validation, Decimal128 storage, duplicate code;
  * update, list with company counts;
  * delete refused while in use, allowed once unused.
* Plan change:
  * downgrade refused while usage exceeds the new limits;
  * moving to the current plan or an unknown plan is refused;
  * upgrade closes the old history entry and opens a new one.
* Users:
  * filtered by company, with roles;
  * no password hashes in the response;
  * deactivate, then reactivate (sign-in fails, then works).
* Activity log: filters for company, actor, event prefix, text and date.
* Backups:
  * a company export contains only that company's data, in Extended JSON;
  * downloads are attachments;
  * path traversal → 404;
  * a full `mongodump` is about 15 MB in 3.5 s at scale 5;
  * deleting a backup removes the record and the file.

The suite cleans up after itself: test companies, plans, users, mails and
backup files are removed.
