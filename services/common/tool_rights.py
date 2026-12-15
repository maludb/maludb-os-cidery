"""Which right a read tool asks for (db/024_roles.sql; docs/20-user-roles.md).

A person reaches the records and activity servers with their own identity (under the Business OS their action
token; standalone through the assistant, which names their rights). A tool is theirs when they hold ANY of the
rights it asks for — the same rights the screens ask for, so the assistant answers what the menu shows and no
more. A tool this file does not know is the admin's alone (deny by default). An agent is limited by the kernel's
tool grants instead, and a named access token (Setup > AI access tokens, made by an admin) sees every tool.
"""
from __future__ import annotations

from . import db

ADMIN = "cidery.admin"
EVERY_READ = "*.read"            # a tool that searches across every function: the holder of every read right

# Longest prefix wins; an exact name beats a prefix.
_EXACT: dict[str, tuple[str, ...]] = {
    "app_roles": (),                                                   # the catalogue itself: anyone admitted
    "records_search": (EVERY_READ,),
    "trace_forward": ("compliance.read", "quality.read"),
    "trace_backward": ("compliance.read", "quality.read"),
    "orders_find": ("sales.read",), "order_status": ("sales.read",), "orders_history": ("sales.read",),
    "standing_orders_find": ("sales.read",), "demand_projection": ("sales.read",),
    "production_projection": ("processing.read",), "purchase_projection": ("purchasing.read",),
    "co_product_dispositions": ("processing.read",),
    "cost_inventory_valuation": ("inventory.read",),
    "receiving_open_orders": ("receiving.read", "purchasing.read"),
    "receiving_price_history": ("purchasing.read",), "receiving_supplier_performance": ("purchasing.read",),
    "product_approvals_needed": ("compliance.read",),
    "product_find": ("processing.read", "sales.read", "packaging.read"),
    # The kernel's resolvers (a label → an id, before an action): whoever sees or works with the kind.
    "find_batch": ("processing.read",), "find_press_run": ("processing.read",), "find_order": ("processing.read",),
    "find_vessel": ("processing.read",), "find_equipment": ("processing.read",), "find_reservation": ("processing.read",),
    "find_product": ("processing.read", "sales.read", "packaging.read"),
    "find_customer": ("sales.read",), "find_sales_order": ("sales.read",), "find_standing_order": ("sales.read",),
    "find_item": ("purchasing.read", "packaging.read"), "find_po": ("purchasing.read",), "find_supplier": ("purchasing.read",),
    "find_keg": ("packaging.read",), "find_packaging_run": ("packaging.read",),
    "find_lot": ("receiving.read",), "find_receipt": ("receiving.read",),
    "find_report": ("compliance.read",),
    "find_location": (), "find_premises": (), "find_reason": (),     # reference lists every screen uses
}
_PREFIX: tuple[tuple[str, tuple[str, ...]], ...] = (
    ("compliance_", ("compliance.read",)),
    ("inventory_", ("inventory.read",)),
    ("packaging_", ("packaging.read",)), ("keg_", ("packaging.read",)),
    ("production_", ("processing.read",)), ("batch_", ("processing.read",)), ("equipment_", ("processing.read",)),
    ("recipe_", ("processing.read",)), ("cost_", ("processing.read",)),
    ("quality_", ("quality.read",)),
    ("receiving_", ("receiving.read",)),
    ("activity_", ("activity.read",)),
)


def needs(tool: str) -> tuple[str, ...] | None:
    """The rights (any of) a tool asks for; () = anyone admitted; None = unknown (the admin's alone)."""
    if tool in _EXACT:
        return _EXACT[tool]
    for prefix, rights in _PREFIX:
        if tool.startswith(prefix):
            return rights
    return None


def allows(rights: set[str], tool: str) -> bool:
    if ADMIN in rights:
        return True
    asked = needs(tool)
    if asked is None:
        return False
    if asked == ():
        return True
    if EVERY_READ in asked:
        return "__every_read__" in rights
    return any(r in rights for r in asked)


async def every_read() -> set[str]:
    rows = await db.fetch_all("app", "SELECT right_key FROM app.app_rights WHERE right_key LIKE '%%.read'")
    return {str(r["right_key"]) for r in rows}


async def with_marker(rights: set[str]) -> set[str]:
    """The set plus a marker when it holds every read right (what a cross-function search asks for)."""
    rights = set(rights)
    if rights >= await every_read():
        rights.add("__every_read__")
    return rights


async def rights_of_member(member_id: int) -> set[str]:
    """Every right the roles of the user linked to a kernel member give (the catalogue's word, not the token's)."""
    rows = await db.fetch_all("app", """SELECT DISTINCT rr.right_key FROM app.users u JOIN app.app_role_rights rr ON rr.role_key = ANY (u.roles)
                                         WHERE u.os_member_id = %s AND u.status = 'active'""", (member_id,))
    return await with_marker({str(r["right_key"]) for r in rows})
