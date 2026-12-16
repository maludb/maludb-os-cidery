# User roles — (application, function)

*Built 2026-12-15. Schema: `db/024_roles.sql`. Proof: `scripts/prove-roles.sh`.*

## The rule

Every application of the suite makes its functionality available through user roles, and a role has two parts:
the **application** and the **function** — `cidery, purchasing`. In Cidery the application is always `cidery`
(`config('os.app_key')`); the function is the role's key. The Business OS kernel grants a role *on an application*,
so the pair is exactly what a kernel grant already is; standalone, the Users screen assigns the same keys.

- A person holds a **set** of roles (`app.users.roles`).
- A role is a bundle of **rights**. Every function has two: `<function>.read` (see its screens and ask about its
  records) and `<function>.write` (change them). Two more stand alone: `activity.read` and `cidery.admin`.
- Code never names a role. It asks for a right; the catalogue says which roles give it.

## The roles

| Role | Changes (`.write`) | Also sees (`.read`) |
|---|---|---|
| `cidery, admin` | everything; users, organization, premises, locations, racks, standard costs, AI access tokens; approves adjustments and counts | everything |
| `cidery, purchasing` | purchase orders (create, change, **approve**, cancel, close short), vendors, items (ingredients and materials), item classes | receiving, inventory |
| `cidery, receiving` | receipts (create, post, put away), lots | purchasing, inventory |
| `cidery, inventory` | transfers, adjustments, stock counts (an admin approves adjustments and counts) | purchasing, receiving |
| `cidery, processing` | products, recipes, production orders, press runs, batches, vessels, equipment, reservations, tank positions, dispositions | purchasing, receiving, inventory, packaging, quality |
| `cidery, packaging` | packaging runs and configurations, kegs, packaging a customer order, equipment status and reservations | processing, inventory, quality, sales |
| `cidery, quality` | lab readings, sensory, specifications, certificates, releases | receiving, inventory, processing, packaging |
| `cidery, compliance` | TTB reports, reason codes, label approvals, tax classes, loss approvals, removals, shipping an order, customers | every function, activity |
| `cidery, sales` | customers, customer orders, standing orders, order import, forecast; sees prices | inventory, packaging, shipping |
| `cidery, shipping` | ships customer orders, removals | sales, inventory, packaging |
| `cidery, viewer` | nothing | every function, activity |

Open to anyone signed in: the dashboard frame, Ask me anything, their own profile and 2FA.

Three reads stand apart from the functions (db/026, 2026-12-15 — the owner's decision that purchasing, receiving and
inventory see no Setup, Reports or Planning items): `setup.read` (the reference lists: premises, locations, units,
reason codes — held by every role but purchasing, receiving and inventory), `reports.read` (the inventory valuation
report) and `planning.read` (suggested purchases) — the last two held by admin, compliance and viewer only. Forms
still fill their selects from the reference lists; only the list screens are gated. Items and item classes sit in
the Purchasing menu group.

The "also sees" column is data (`app.app_role_rights`), chosen so that a function can read what it works from.
Changing it is a new `db/` file that inserts or deletes rows — no code changes.

One write stands apart too (db/033, 2026-12-16 — the owner's decision that the people who buy, receive and keep a
lot can release it): `lots.release`, a release decision on a lot (release, hold, reject, back to quarantine), held
by admin, quality, purchasing, receiving and inventory. Batch releases, a lot's attributes and its certificates stay
with `quality.write`.

## Where a right is asked

| Place | How |
|---|---|
| A screen (GET) | `require_right('<function>.read')` — 403 otherwise |
| A write (POST) and its form | `require_right('<function>.write')`; several rights = any of them |
| A button or link in a view | `user_has_right($user, …)` |
| The menu | each item's `rights` in `app/navigation.php`; `navigation_for($user)` drops what a person cannot open and a group left empty |
| The dashboard | each card's `right`; recent activity needs `activity.read` |
| The record picker | each source's `rights` in `app/pickers.php` |
| The records and activity MCP tools, for a person | `services/common/tool_rights.py` — the tool's right, checked against the roles of the user the token names (under the kernel) or the rights the standalone assistant passes for the person. A tool the file does not know is the admin's alone. |
| The actions (kernel's actions server, standalone assistant) | they POST to the same handlers as the person, so the handler's `require_right` decides |

Not limited by a person's roles: an **agent** (the kernel's tool grants limit it) and a **named access token** made by an
admin under Setup → AI access tokens (it sees every tool).

## Under the Business OS

The catalogue is published by the records server's `app_roles` tool (`os.app-roles/1`). After `db/024` is applied a
super-admin presses **Read roles from the application** on Cidery's Access tab (or the installer runs
`application_roles_refresh`): the kernel adds the new roles and withdraws `owner` and `production`. Grants are then
made per person, department or site as any set of the eleven. Sign-on claims and the directory feed carry the role
keys; `os_roles_from_kernel()` keeps those the catalogue offers and writes them to `users.roles` (and `os_roles`).
Until a grant is re-made, a withdrawn key the kernel still names is read as: `owner` → admin, `production` →
processing + packaging. A super-admin always holds admin.

## Migration of existing people (db/024)

`owner` → admin; `production` → processing + packaging; `receiving` → purchasing + receiving + inventory;
`sales` → sales + shipping; `quality`, `compliance`, `viewer` unchanged. Nobody loses the ability to change what
they could change before, with one deliberate exception: the old sales role could package a customer order —
that is now the packaging function's. What changes for everyone but admin, compliance and viewer is what they
**see**: before, any signed-in person saw every screen; now a person sees the functions their roles read.

## Adding a function

1. A new `db/0NN_*.sql`: rows in `app.app_rights` (`x.read`, `x.write`), `app.app_roles` (`x`), `app.app_role_rights`.
2. The handlers ask `require_right('x.read' | 'x.write')`; the menu items name `x.read`; tools get a row in `tool_rights.py`.
3. `docs/05-action-manifest.md` Role column names `x`; rebuild both registries.
4. Under the kernel: Read roles from the application; grant.
