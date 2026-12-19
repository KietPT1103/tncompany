import React from "react";
import PayrollLookupPage from "./features/payroll-publication/PayrollLookupPage";
import RevenuePage from "./features/revenue/RevenuePage";
import RevenueLinkPage from "./features/revenue/RevenueLinkPage";
import OutsideExpensesPage from "./features/outside-expenses/OutsideExpensesPage";
import StoresPage from "./features/stores/StoresPage";
import RevenueSheetsPage from "./features/revenue-sheets/RevenueSheetsPage";
import StoreSalesGuard from "./components/StoreSalesGuard";
import { Navigate, Outlet, Route, Routes, useLocation } from "react-router-dom";
import { pages } from "./data/siteData";
import LandingApp from "./LandingApp";
import DashboardLayout from "./app/(dashboard)/layout";
import BillsPage from "./app/(dashboard)/bills/page";
import PosPage from "./app/(dashboard)/pos/page";
import BarBoardPage from "./app/(dashboard)/bar/page";
import AccountManagementPage from "./app/(dashboard)/accounts-page";
import ActivityLogsPage from "./app/(dashboard)/activity-logs/page";
import CategoryManagementPage from "./app/(dashboard)/categories/page";
import DashboardPage from "./app/(dashboard)/page";
import OverviewPage from "./app/(dashboard)/overview/page";
import InternalInvoicesPage from "./app/(dashboard)/internal-invoices/page";
import PayrollPage from "./app/(dashboard)/payroll/page";
import EmployeesPage from "./app/(dashboard)/employees/page";
import SalaryEstimatePage from "./app/(dashboard)/payroll-estimate-page";
import ProductsPage from "./app/(dashboard)/product/page";
import IngredientsPage from "./pages/IngredientsPage";
import SuppliersPage from "./pages/SuppliersPage";
import InventoryChecksPage from "./app/(dashboard)/product/checks/page";
import InventoryIssuesPage from "./app/(dashboard)/product/issues/page";
import InventoryReceiptsPage from "./app/(dashboard)/product/receipts/page";
import FieldInventoryReceiptsPage from "./app/(dashboard)/inventory-receipts/page";
import ManualInventoryReceiptPage from "./app/(dashboard)/inventory-receipts/manual/page";
import FieldInventoryReceiptDetailPage from "./app/(dashboard)/inventory-receipts/[id]/page";
import InventoryWorkspacePage from "./app/(dashboard)/inventory/page";
import ProductSalesReportPage from "./app/(dashboard)/reports/products/page";
import DailyRevenueReportPage from "./app/(dashboard)/reports/revenue/page";
import IngredientUsagePage from "./app/(dashboard)/reports/ingredient-usage/page";
import KitchenReconciliationPage from "./features/kitchen-reconciliation/KitchenReconciliationPage";
import DailyProfitPage from "./app/(dashboard)/reports/profit/page";
import SocialListeningPage from "./app/(dashboard)/social-listening/page";
import GestureStudioPage from "./app/(dashboard)/gesture-studio/page";
import DustRitualPage from "./app/dust-ritual/page";
import DownloadAppPage from "./app/download-app/page";
import DownloadAdminAppPage from "./app/download-admin-app/page";
import DownloadInventoryPrintHelperPage from "./app/download-inventory-print-helper/page";
import EditSeoArticlePage from "./app/(dashboard)/seo-articles/[id]/page";
import NewSeoArticlePage from "./app/(dashboard)/seo-articles/new/page";
import SeoArticlesPage from "./app/(dashboard)/seo-articles/page";
import TaxInvoicesPage from "./app/(dashboard)/tax-invoices/page";
import TimesheetPage from "./app/(dashboard)/timesheet/page";
import SampleBillProductsPage from "./app/(dashboard)/sample-bills/products/page";
import CoffeeSampleBillsPage from "./app/(dashboard)/sample-bills/coffee/page";
import HotpotSampleBillsPage from "./app/(dashboard)/sample-bills/hotpot/page";
import FarmSampleBillsPage from "./app/(dashboard)/sample-bills/farm/page";
import LoginPage from "./app/login/page";
import RoleGuard from "./components/RoleGuard";
import CashierOpenShiftGuard from "./components/CashierOpenShiftGuard";
import SeoManager from "./components/SeoManager";
import ArticlesIndexPage from "./app/tin-tuc/ArticlesIndexPage";
import ArticleDetailPage from "./app/tin-tuc/ArticleDetailPage";
import { useAuth } from "./context/AuthContext";
import { getDefaultRouteForUser } from "./lib/permissions";
import { normalizeAdminHref } from "./router/pathUtils";

function LegacyRevenueRedirect() {
  const { search } = useLocation();
  return <Navigate to={`/doanh-thu${search}`} replace />;
}

function ProtectedLayout({ allowedRoles, permission, inferPermission = true }) {
  return (
    <RoleGuard
      allowedRoles={allowedRoles}
      permission={permission}
      inferPermission={inferPermission}
    >
      <Outlet />
    </RoleGuard>
  );
}

function AdminLayout() {
  return (
    <DashboardLayout>
      <Outlet />
    </DashboardLayout>
  );
}

function InventoryAdminPage({ children, permission, allowBartender = false }) {
  const { role } = useAuth();
  return (
    <RoleGuard
      allowedRoles={["admin", "manager", "user", "server", "bartender"]}
      permission={allowBartender && role === "bartender" ? undefined : permission}
      inferPermission={false}
    >
      <DashboardLayout>{children}</DashboardLayout>
    </RoleGuard>
  );
}

function AdminIndexPage() {
  const { user, loading } = useAuth();

  if (loading) {
    return null;
  }

  if (!user) {
    return <Navigate to="/login" replace />;
  }

  const nextPath = getDefaultRouteForUser(user);
  return nextPath === "/" ? <DashboardPage /> : <Navigate to={normalizeAdminHref(nextPath)} replace />;
}

export function App() {
  const landingHashes = pages.filter((page) => page.hash !== "/" && page.hash !== "/tin-tuc").map((page) => page.hash);

  return (
    <>
      <SeoManager />
      <Routes>
        <Route path="/" element={<LandingApp />} />
        <Route path="/home" element={<Navigate to="/" replace />} />
        <Route path="/login" element={<LoginPage />} />
        <Route path="/tra-cuu-luong" element={<PayrollLookupPage />} />
        <Route path="/doanh-thu" element={<RevenuePage />} />
        <Route path="/d/:link" element={<RevenueLinkPage />} />
        <Route path="/revenue" element={<LegacyRevenueRedirect />} />
        <Route path="/bills" element={<Navigate to="/admin/bills" replace />} />
        <Route path="/revenue-sheets" element={<Navigate to="/admin/revenue-sheets" replace />} />
        <Route
          element={
            <ProtectedLayout
              allowedRoles={["admin", "user", "server", "bartender"]}
              inferPermission={false}
            />
          }
        >
          <Route path="/pos" element={<RoleGuard permission={["bills.access", "bar.checkout"]}><StoreSalesGuard><PosPage /></StoreSalesGuard></RoleGuard>} />
          <Route path="/bar" element={<StoreSalesGuard><BarBoardPage /></StoreSalesGuard>} />
        </Route>
        <Route path="/gesture-studio" element={<GestureStudioPage />} />
        <Route path="/dust-ritual" element={<DustRitualPage />} />
        <Route path="/tai-app" element={<DownloadAppPage />} />
        <Route path="/tai-app-admin" element={<DownloadAdminAppPage />} />
        <Route path="/tai-cai-dat-may-in" element={<DownloadInventoryPrintHelperPage />} />
        <Route
          path="/admin/inventory"
          element={
            <InventoryAdminPage permission={["inventory_checks.access", "inventory_receipts.view", "inventory_issues.access", "inventory_stock.view", "inventory_history.access", "preparation_receipts.access", "inventory_raw_closings.access", "inventory_prepared_closings.access", "preparation_inventory.access"]}>
              <InventoryWorkspacePage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product"
          element={
            <InventoryAdminPage permission={["product.access", "products.selling.view"]}>
              <ProductsPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product/ingredients"
          element={
            <InventoryAdminPage permission="ingredients.access">
              <IngredientsPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product/suppliers"
          element={
            <InventoryAdminPage permission="suppliers.access">
              <SuppliersPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product/checks"
          element={
            <InventoryAdminPage permission="inventory_checks.access">
              <InventoryChecksPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product/issues"
          element={
            <InventoryAdminPage permission="inventory_issues.access">
              <InventoryIssuesPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/product/receipts"
          element={
            <InventoryAdminPage permission="inventory_receipts.view">
              <Navigate to="/admin/inventory?tab=evidence" replace />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/inventory-receipts"
          element={
            <InventoryAdminPage permission="inventory_receipts.view">
              <Navigate to="/admin/inventory?tab=evidence" replace />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin/inventory-receipts/manual" element={<Navigate to="/admin/inventory?tab=evidence" replace />} />
        <Route path="/admin/inventory-receipts/:id"
          element={
            <InventoryAdminPage permission="inventory_receipts.view">
              <FieldInventoryReceiptDetailPage />
            </InventoryAdminPage>
          }
        />
        <Route
          path="/admin"
          element={
            <ProtectedLayout
              allowedRoles={["admin", "manager", "user", "server"]}
              inferPermission={false}
            />
          }
        >
          <Route path="gesture-studio" element={<Navigate to="/gesture-studio" replace />} />
          <Route path="pos" element={<Navigate to="/pos" replace />} />
          <Route path="bar" element={<Navigate to="/bar" replace />} />
          <Route element={<CashierOpenShiftGuard />}>
            <Route element={<AdminLayout />}>
              <Route index element={<AdminIndexPage />} />
              <Route element={<ProtectedLayout />}>
              <Route element={<ProtectedLayout allowedRoles={["admin"]} permission="dashboard.access" />}>
                <Route path="cost" element={<DashboardPage />} />
                <Route path="overview" element={<OverviewPage />} />
              </Route>
              <Route element={<ProtectedLayout allowedRoles={["admin"]} inferPermission={false} />}>
                <Route path="employees" element={<EmployeesPage />} />
                <Route path="outside-expenses" element={<OutsideExpensesPage />} />
                <Route path="stores" element={<StoresPage />} />
                <Route path="revenue-sheets" element={<RevenueSheetsPage />} />
              </Route>
              <Route path="bills" element={<BillsPage />} />
              <Route path="payroll-estimate" element={<SalaryEstimatePage />} />
              <Route path="reports/products" element={<ProductSalesReportPage />} />
              <Route path="reports/revenue" element={<DailyRevenueReportPage />} />
              <Route path="reports/ingredient-usage" element={<IngredientUsagePage />} />
              <Route path="reports/kitchen-reconciliation" element={<RoleGuard allowedRoles={["admin"]} inferPermission={false}><KitchenReconciliationPage /></RoleGuard>} />
              <Route path="reports/profit" element={<DailyProfitPage />} />
              <Route path="virtual-bills" element={<Navigate to="/admin/sample-bills/coffee" replace />} />
              <Route path="sample-bills/products" element={<SampleBillProductsPage />} />
              <Route path="sample-bills/coffee" element={<CoffeeSampleBillsPage />} />
              <Route path="sample-bills/hotpot" element={<HotpotSampleBillsPage />} />
              <Route path="sample-bills/farm" element={<FarmSampleBillsPage />} />
              <Route path="product" element={<ProductsPage />} />
              <Route path="product/suppliers" element={<SuppliersPage />} />
              <Route path="product/checks" element={<InventoryChecksPage />} />
              <Route path="product/issues" element={<InventoryIssuesPage />} />
              <Route path="product/receipts" element={<Navigate to="/admin/inventory?tab=evidence" replace />} />
              <Route path="inventory-receipts" element={<Navigate to="/admin/inventory?tab=evidence" replace />} />
              <Route path="inventory-receipts/manual" element={<Navigate to="/admin/inventory?tab=evidence" replace />} />
              <Route path="inventory-receipts/:id" element={<FieldInventoryReceiptDetailPage />} />
              <Route path="categories" element={<CategoryManagementPage />} />
              <Route path="accounts" element={<AccountManagementPage />} />
              <Route path="activity-logs" element={<ActivityLogsPage />} />
              <Route path="internal-invoices" element={<InternalInvoicesPage />} />
              <Route path="payroll" element={<PayrollPage />} />
              <Route path="social-listening" element={<SocialListeningPage />} />
              <Route path="seo-articles" element={<SeoArticlesPage />} />
              <Route path="seo-articles/new" element={<NewSeoArticlePage />} />
              <Route path="seo-articles/:id" element={<EditSeoArticlePage />} />
              <Route path="tax-invoices" element={<TaxInvoicesPage />} />
              <Route path="timesheet" element={<TimesheetPage />} />
              </Route>
            </Route>
          </Route>
        </Route>
        {landingHashes.map((path) => (
          <Route key={path} path={path} element={<LandingApp />} />
        ))}
        <Route path="/tin-tuc" element={<ArticlesIndexPage />} />
        <Route path="/tin-tuc/:slug" element={<ArticleDetailPage />} />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </>
  );
}

export default App;
