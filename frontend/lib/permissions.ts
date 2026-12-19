// What a signed-in team account may open. The server enforces the same rules
// (backend app/Support/Permissions.php); this file only decides what to show.

type Account = { role?: string; permissions?: string[] | null } | null | undefined;

export const isStaff = (user: Account) => user?.role === "admin" || user?.role === "supervisor";

/** The owner can do everything; a supervisor only what was ticked for them. */
export const can = (user: Account, permission: string) =>
  user?.role === "admin" || (user?.role === "supervisor" && !!user.permissions?.includes(permission));

/** Admin screens, in menu order. "owner" screens are never open to supervisors. */
const PAGES: [string, string][] = [
  ["/admin/analytics", "analytics.view"],
  ["/admin/users", "users.view"],
  ["/admin/sellers", "sellers.view"],
  ["/admin/managed-sellers", "managed.view"],
  ["/admin/products", "products.view"],
  ["/admin/orders", "orders.view"],
  ["/admin/categories", "categories.view"],
  ["/admin/reviews", "reviews.manage"],
  ["/admin/subscriptions", "managed.billing"],
  ["/admin/conversations", "conversations.view"],
  ["/admin/penalties", "penalties.manage"],
  ["/admin/support", "support.view"],
  ["/admin/audit", "audit.view"],
  ["/admin/team", "owner"],
];

export function canOpen(user: Account, path: string) {
  if (!isStaff(user)) return false;
  if (user?.role === "admin") return true;
  const page = PAGES.find(([p]) => path === p || path.startsWith(p + "/"));
  return !!page && can(user, page[1]);
}

/** Where to send a team account that asks for a screen it cannot open. */
export const firstAdminPage = (user: Account) => PAGES.find(([p]) => canOpen(user, p))?.[0] ?? "/profile";

/** The permission screen: one card per area of the platform. */
export const PERMISSION_GROUPS: { key: string; permissions: string[] }[] = [
  { key: "analytics", permissions: ["analytics.view"] },
  { key: "users", permissions: ["users.view", "users.manage"] },
  { key: "orders", permissions: ["orders.view", "orders.manage"] },
  { key: "support", permissions: ["support.view", "support.manage"] },
  { key: "managed", permissions: ["managed.view", "managed.manage", "managed.billing"] },
  { key: "categories", permissions: ["categories.view", "categories.manage", "categories.delete"] },
  { key: "sellers", permissions: ["sellers.view", "sellers.manage"] },
  { key: "products", permissions: ["products.view", "products.manage"] },
  { key: "moderation", permissions: ["reviews.manage", "penalties.manage"] },
  { key: "conversations", permissions: ["conversations.view", "conversations.reply"] },
  { key: "audit", permissions: ["audit.view"] },
];

/** Ready-made choices. "supervisor": daily work, without banning people or touching money. */
export const PRESETS: Record<string, string[]> = {
  supervisor: [
    "analytics.view", "users.view", "orders.view", "orders.manage", "support.view", "support.manage",
    "managed.view", "managed.manage", "categories.view", "categories.manage",
  ],
  viewer: ["analytics.view", "users.view", "orders.view", "support.view", "managed.view", "categories.view", "sellers.view", "products.view"],
};
