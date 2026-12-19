import { test, expect } from "@playwright/test";

const operator = { id: "1", name: "Synthetic operator", email: "operator@example.test", role: "super_admin", status: "active", schoolId: null };
const analytics = {
  range: { key: "7d", timezone: "UTC", from: "2026-12-13T00:00:00+00:00", to: "2026-12-19T12:00:00+00:00" },
  metrics: { pageViews: 120, visits: 70, demoRequests: 3, demoRequestsPerPageView: 2.5 },
  trend: [{ date: "2026-12-19T10:00:00Z", count: 20 }],
  paths: [{ path: "/fr/", count: 70 }], countries: [{ country: "MA", count: 80 }],
  devices: [{ device: "desktop", count: 90 }], referrers: [{ referrer: "google.com", count: 40 }],
  languages: [{ language: "fr", count: 70 }], sampleInterval: 1, analyticsStatus: "fresh",
};
const lead = { id: 42, school_name: "Atlas School", city: "Rabat", email: "lead@example.test", fleet_size: "1 à 9 véhicules", status: "new", created_at: "2026-12-19T10:00:00Z" };

async function openSuperAdmin(page, handlers = {}) {
  await page.addInitScript((user) => {
    localStorage.setItem("token", "synthetic-test-token");
    localStorage.setItem("auth_user", JSON.stringify(user));
    localStorage.setItem("app-lang", "fr");
  }, operator);
  await page.route("**/*", (route) => new URL(route.request().url()).hostname === "127.0.0.1" ? route.continue() : route.abort());
  await page.route(/^http:\/\/127\.0\.0\.1:5176\/api\//, async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace("/api", "");
    if (path === "/me") return route.fulfill({ json: { user: operator } });
    if (path === "/firebase-token") return route.fulfill({ status: 503, json: { message: "mocked" } });
    if (handlers[path]) return handlers[path](route);
    if (path === "/super-admin/schools") return route.fulfill({ json: { schools: [] } });
    if (path === "/super-admin/admins") return route.fulfill({ json: { admins: [] } });
    if (path === "/super-admin/firebase-syncs") return route.fulfill({ json: { data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 } });
    if (path === "/super-admin/audit-logs") return route.fulfill({ json: { data: [], current_page: 1, last_page: 1, total: 0, per_page: 20 } });
    if (path === "/super-admin/account") return route.fulfill({ json: { account: { name: operator.name, email: operator.email, phone: "" } } });
    if (path === "/super-admin/account/sessions") return route.fulfill({ json: { sessions: [] } });
    return route.fulfill({ json: {} });
  });
  await page.goto("/super-admin");
  await expect(page.getByRole("heading", { name: "Super Admin", exact: true })).toBeVisible();
}

test("landing analytics shows real metric labels, breakdowns, and range selection", async ({ page }) => {
  const requestedRanges = [];
  await openSuperAdmin(page, {
    "/super-admin/landing/analytics": async (route) => {
      requestedRanges.push(new URL(route.request().url()).searchParams.get("range"));
      return route.fulfill({ json: analytics });
    },
  });
  await page.getByRole("button", { name: "Landing / Analytics", exact: true }).click();
  await expect(page.getByText("Landing performance")).toBeVisible();
  await expect(page.getByText("Page views", { exact: true })).toBeVisible();
  await expect(page.getByText("Demo requests per page view", { exact: true })).toBeVisible();
  await expect(page.getByText("Unique visitors", { exact: false })).toHaveCount(0);
  await expect(page.getByText("google.com")).toBeVisible();
  await page.getByRole("button", { name: "Last 30 days" }).click();
  await expect.poll(() => requestedRanges.at(-1)).toBe("30d");
});

test("analytics unavailable state offers retry and never substitutes zero metrics", async ({ page }) => {
  let attempts = 0;
  await openSuperAdmin(page, {
    "/super-admin/landing/analytics": async (route) => {
      attempts += 1;
      if (attempts === 1) return route.fulfill({ status: 503, json: { message: "mocked failure" } });
      return route.fulfill({ json: { ...analytics, analyticsStatus: "unavailable", metrics: { pageViews: null, visits: null, demoRequests: 0, demoRequestsPerPageView: null }, trend: [], paths: [], countries: [], devices: [], referrers: [], languages: [] } });
    },
  });
  await page.getByRole("button", { name: "Landing / Analytics", exact: true }).click();
  await expect(page.getByRole("alert")).toBeVisible();
  const attemptsBeforeRetry = attempts;
  await page.getByRole("button", { name: "Retry" }).click();
  await expect.poll(() => attempts).toBe(attemptsBeforeRetry + 1);
  await expect(page.getByText("Unavailable", { exact: true }).first()).toBeVisible();
});

test("analytics exposes loading and empty states", async ({ page }) => {
  let releaseResponse;
  await openSuperAdmin(page, {
    "/super-admin/landing/analytics": async (route) => new Promise((resolve) => {
      releaseResponse = async () => { await route.fulfill({ json: { ...analytics, metrics: { pageViews: 0, visits: 0, demoRequests: 0, demoRequestsPerPageView: null }, trend: [], paths: [], countries: [], devices: [], referrers: [], languages: [], analyticsStatus: "fresh" } }); resolve(); };
    }),
  });
  await page.getByRole("button", { name: "Landing / Analytics", exact: true }).click();
  await expect(page.getByRole("status").filter({ hasText: "Loading" })).toBeVisible();
  await releaseResponse();
  await expect(page.getByText("No analytics data for this period.").first()).toBeVisible();
});

test("analytics never renders malformed conversion values", async ({ page }) => {
  await openSuperAdmin(page, {
    "/super-admin/landing/analytics": async (route) => route.fulfill({ json: { ...analytics, metrics: { pageViews: 79, visits: 76, demoRequests: 3, demoRequestsPerPageView: "NaN" } } }),
  });
  await page.getByRole("button", { name: "Landing / Analytics", exact: true }).click();
  await expect(page.getByText("Unavailable", { exact: true })).toBeVisible();
  await expect(page.getByText("NaN", { exact: false })).toHaveCount(0);
  await expect(page.getByText("Infinity", { exact: false })).toHaveCount(0);
});

test("demo request search, detail, and status changes use authenticated API endpoints", async ({ page }) => {
  const calls = [];
  let updated = { ...lead };
  await openSuperAdmin(page, {
    "/super-admin/demo-requests": async (route) => {
      calls.push(new URL(route.request().url()).searchParams.toString());
      return route.fulfill({ json: { data: [updated], current_page: 1, last_page: 2, total: 21, per_page: 20 } });
    },
    "/super-admin/demo-requests/42": async (route) => route.fulfill({ json: { data: updated } }),
    "/super-admin/demo-requests/42/status": async (route) => {
      updated = { ...updated, status: route.request().postDataJSON().status };
      return route.fulfill({ json: { data: updated } });
    },
  });
  await page.getByRole("button", { name: "Demo Requests", exact: true }).click();
  await expect(page.getByRole("cell", { name: "Atlas School" })).toBeVisible();
  await page.getByLabel("Search school, city, or email").fill("Atlas");
  await page.getByRole("button", { name: "Apply filters" }).click();
  await expect.poll(() => calls.at(-1)).toContain("search=Atlas");
  await page.getByRole("button", { name: "Next" }).click();
  await expect.poll(() => calls.at(-1)).toContain("page=2");
  await page.getByRole("button", { name: "View" }).click();
  const dialog = page.getByRole("dialog", { name: "Demo request details" });
  await expect(dialog.getByText("lead@example.test")).toBeVisible();
  await dialog.getByLabel("Status").selectOption("qualified");
  await expect(dialog.getByRole("status")).toHaveText("Status updated.");
  await expect.poll(() => updated.status).toBe("qualified");
});

test("failed lead status update keeps the current status and shows an error", async ({ page }) => {
  await openSuperAdmin(page, {
    "/super-admin/demo-requests": async (route) => route.fulfill({ json: { data: [lead], current_page: 1, last_page: 1, total: 1, per_page: 20 } }),
    "/super-admin/demo-requests/42": async (route) => route.fulfill({ json: { data: lead } }),
    "/super-admin/demo-requests/42/status": async (route) => route.fulfill({ status: 500, json: { message: "Synthetic failure" } }),
  });
  await page.getByRole("button", { name: "Demo Requests", exact: true }).click();
  await page.getByRole("button", { name: "View" }).click();
  const dialog = page.getByRole("dialog", { name: "Demo request details" });
  await dialog.getByLabel("Status").selectOption("qualified");
  await expect(dialog.getByRole("status")).toHaveText("Could not update status. Please retry.");
  await expect(dialog.getByLabel("Status")).toHaveValue("new");
});
