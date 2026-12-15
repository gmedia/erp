import { LoaderCircle } from 'lucide-react';
import { lazy, Suspense } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import GuestRoute from './components/guest-route';
import { PortalRoute } from './components/portal/PortalRoute';
import ProtectedRoute from './components/protected-route';
import { renderModuleRoutes } from './route-modules/module-routes';

// Loading fallback for lazy-loaded pages
const PageLoader = () => (
    <div className="flex h-screen w-full items-center justify-center bg-background">
        <LoaderCircle className="h-8 w-8 animate-spin text-muted-foreground" />
    </div>
);

// --- Auth pages (guest only) ---
const Login = lazy(() => import('./pages/auth/login'));
const ForgotPassword = lazy(() => import('./pages/auth/forgot-password'));
const ResetPassword = lazy(() => import('./pages/auth/reset-password'));
const VerifyEmail = lazy(() => import('./pages/auth/verify-email'));
const ConfirmPassword = lazy(() => import('./pages/auth/confirm-password'));
const TwoFactorChallenge = lazy(
    () => import('./pages/auth/two-factor-challenge'),
);
const SocialCallback = lazy(() => import('./pages/auth/social-callback'));

// --- External portal (token portal terpisah dari sesi staf; T5B-PR3 #1294, T5B-PR5 #1296) ---
const PortalLogin = lazy(() => import('./pages/portal/login'));
const PortalCustomer = lazy(() => import('./pages/portal/customer/index'));
const PortalVendor = lazy(() => import('./pages/portal/vendor'));
const PortalAccounts = lazy(() => import('./pages/portal-accounts/index'));

// --- Main pages ---
const Dashboard = lazy(() => import('./pages/dashboard'));

// Master Data
const Branches = lazy(() => import('./pages/branches/index'));
const Companies = lazy(() => import('./pages/companies/index'));
const Intercompany = lazy(() => import('./pages/intercompany/index'));
const Departments = lazy(() => import('./pages/departments/index'));
const Positions = lazy(() => import('./pages/positions/index'));
const Employees = lazy(() => import('./pages/employees/index'));
const HrLeaves = lazy(() => import('./pages/hr-leaves/index'));
const RecruitmentVacancies = lazy(
    () => import('./pages/hr-recruitment/vacancies/index'),
);
const RecruitmentApplicants = lazy(
    () => import('./pages/hr-recruitment/applicants/index'),
);
const RecruitmentOffers = lazy(
    () => import('./pages/hr-recruitment/offers/index'),
);
const HrEss = lazy(() => import('./pages/hr-ess/index'));
const Customers = lazy(() => import('./pages/customers/index'));
const CustomerCategories = lazy(
    () => import('./pages/customer-categories/index'),
);
const Suppliers = lazy(() => import('./pages/suppliers/index'));
const TaxRules = lazy(() => import('./pages/tax-rules/index'));
const HrAttendance = lazy(() => import('./pages/hr-attendance/index'));
const TaxInvoices = lazy(() => import('./pages/tax-invoices/index'));
const WithholdingTaxSlips = lazy(
    () => import('./pages/withholding-tax-slips/index'),
);
const ExpenseCategories = lazy(
    () => import('./pages/expense-categories/index'),
);
const PettyCash = lazy(() => import('./pages/petty-cash/index'));
const CashAdvances = lazy(() => import('./pages/cash-advances/index'));
const ExpenseClaims = lazy(() => import('./pages/expense-claims/index'));
const CoretaxExports = lazy(() => import('./pages/coretax-exports/index'));
const CashFlowForecastReport = lazy(
    () => import('./pages/reports/cash-flow-forecast/index'),
);
const TaxReconciliationReport = lazy(
    () => import('./pages/reports/tax-reconciliation/index'),
);
const SupplierCategories = lazy(
    () => import('./pages/supplier-categories/index'),
);

// Products & Inventory
const Products = lazy(() => import('./pages/products/index'));
const ProductCategories = lazy(
    () => import('./pages/product-categories/index'),
);
const Units = lazy(() => import('./pages/units/index'));
const ProductPrices = lazy(() => import('./pages/product-prices/index'));
const DocumentSequences = lazy(
    () => import('./pages/document-sequences/index'),
);
const Warehouses = lazy(() => import('./pages/warehouses/index'));
const WmsLocations = lazy(() => import('./pages/wms/locations/index'));
const HrmShiftPatterns = lazy(() => import('./pages/hrm/shift-patterns/index'));
const HrmShiftRotations = lazy(
    () => import('./pages/hrm/shift-rotations/index'),
);
const HrmShiftSwaps = lazy(() => import('./pages/hrm/shift-swaps/index'));
const HrmOvertimeRules = lazy(() => import('./pages/hrm/overtime-rules/index'));
const HrmAppraisalCycles = lazy(
    () => import('./pages/hrm/appraisal-cycles/index'),
);
const HrmKpiIndicators = lazy(() => import('./pages/hrm/kpi-indicators/index'));
const HrmEmployeeAppraisals = lazy(
    () => import('./pages/hrm/employee-appraisals/index'),
);
const WmsPickWaves = lazy(() => import('./pages/wms/pick-waves/index'));
const WmsPickList = lazy(() => import('./pages/wms/pick-waves/pick-list'));
const WmsPickScanner = lazy(() => import('./pages/wms/pick-waves/scan'));
const WmsBinOccupancy = lazy(
    () => import('./pages/reports/wms-bin-occupancy/index'),
);
const StockMonitor = lazy(() => import('./pages/stock-monitor/index'));
const ReorderPoints = lazy(() => import('./pages/reorder-points/index'));
const LandedCosts = lazy(() => import('./pages/landed-costs/index'));
const ProductLots = lazy(() => import('./pages/product-lots/index'));
const ProductSerials = lazy(() => import('./pages/product-serials/index'));
const StockTransfers = lazy(() => import('./pages/stock-transfers/index'));
const StockAdjustments = lazy(() => import('./pages/stock-adjustments/index'));
const StockMovements = lazy(() => import('./pages/stock-movements/index'));
const InventoryStocktakes = lazy(
    () => import('./pages/inventory-stocktakes/index'),
);

// Assets
const Assets = lazy(() => import('./pages/assets/index'));
const AssetProfile = lazy(() => import('./pages/assets/profile'));
const AssetCategories = lazy(() => import('./pages/asset-categories/index'));
const AssetModels = lazy(() => import('./pages/asset-models/index'));
const AssetLocations = lazy(() => import('./pages/asset-locations/index'));
const AssetMaintenances = lazy(
    () => import('./pages/asset-maintenances/index'),
);
const AssetMovements = lazy(() => import('./pages/asset-movements/index'));
const AssetStocktakes = lazy(() => import('./pages/asset-stocktakes/index'));
const AssetStocktakePerform = lazy(
    () => import('./pages/asset-stocktakes/perform'),
);
const AssetDepreciationRuns = lazy(
    () => import('./pages/asset-depreciation-runs/index'),
);
const AssetDashboard = lazy(() => import('./pages/asset-dashboard/index'));
const FinancialDashboard = lazy(
    () => import('./pages/financial-dashboard/index'),
);
const AgingDashboard = lazy(() => import('./pages/aging-dashboard/index'));

// Accounting
const Accounts = lazy(() => import('./pages/accounts/index'));
const AccountMappings = lazy(() => import('./pages/account-mappings/index'));
const CoaVersions = lazy(() => import('./pages/coa-versions/index'));
const FiscalYears = lazy(() => import('./pages/fiscal-years/index'));
const JournalEntries = lazy(() => import('./pages/journal-entries/index'));
const RecurringJournals = lazy(
    () => import('./pages/recurring-journals/index'),
);
const BankReconciliations = lazy(
    () => import('./pages/bank-reconciliations/index'),
);
const PeriodClosings = lazy(() => import('./pages/period-closings/index'));
const PostingJournals = lazy(() => import('./pages/posting-journals/index'));
const ReportConfigurations = lazy(
    () => import('./pages/report-configurations/index'),
);
const ApiKeys = lazy(() => import('./pages/api-keys/index'));
const PaymentGateways = lazy(() => import('./pages/payment-gateways/index'));
const PosTerminals = lazy(() => import('./pages/pos/terminals/index'));
const PosShifts = lazy(() => import('./pages/pos/shifts/index'));
const PosStockVariances = lazy(() => import('./pages/pos/variances/index'));
const Webhooks = lazy(() => import('./pages/webhooks/index'));
const ExchangeRates = lazy(() => import('./pages/exchange-rates/index'));
const FxRevaluations = lazy(() => import('./pages/fx-revaluations/index'));
const HrOvertime = lazy(() => import('./pages/hr-overtime/index'));
const Projects = lazy(() => import('./pages/projects/index'));
const ProjectDetail = lazy(() => import('./pages/projects/detail'));
const ManufacturingBoms = lazy(() => import('./pages/boms/index'));
const ManufacturingProductionOrders = lazy(
    () => import('./pages/production-orders/index'),
);
const ProjectTimesheets = lazy(() => import('./pages/projects/timesheets'));
const ManufacturingMrp = lazy(() => import('./pages/mrp/index'));
const ManufacturingWorkCenters = lazy(
    () => import('./pages/manufacturing/work-centers/index'),
);
const ManufacturingBomRoutings = lazy(
    () => import('./pages/manufacturing/bom-routings/index'),
);
const ManufacturingCrp = lazy(() => import('./pages/manufacturing/crp/index'));
const ManufacturingQcInspections = lazy(
    () => import('./pages/manufacturing/qc-inspections/index'),
);
const ManufacturingSubcontractOrders = lazy(
    () => import('./pages/manufacturing/subcontract-orders/index'),
);
const ProductionCostVarianceReport = lazy(
    () => import('./pages/reports/production-cost-variance/index'),
);
const HrPayrollRuns = lazy(() => import('./pages/hr/payroll-runs/index'));
const HrPayrollSettings = lazy(
    () => import('./pages/hr/payroll-settings/index'),
);
const CustomerSubscriptions = lazy(() => import('./pages/subscriptions/index'));
const SubscriptionPlans = lazy(
    () => import('./pages/subscriptions/plans/index'),
);
const SubscriptionBillingRuns = lazy(
    () => import('./pages/subscriptions/billing-runs/index'),
);

// AR Module (Accounts Receivable)
const CustomerInvoices = lazy(() => import('./pages/customer-invoices/index'));
const SalesQuotations = lazy(() => import('./pages/sales-quotations/index'));
const CrmLeads = lazy(() => import('./pages/crm-leads/index'));
const CrmOpportunities = lazy(() => import('./pages/crm-opportunities/index'));
const CrmInbox = lazy(() => import('./pages/crm-inbox/index'));
const FieldSalesVisits = lazy(() => import('./pages/field-sales/visits/index'));
const MarketplaceConnections = lazy(
    () => import('./pages/marketplace/connections/index'),
);
const MarketplaceConnectionDetail = lazy(
    () => import('./pages/marketplace/connections/show'),
);
const SalesOrders = lazy(() => import('./pages/sales-orders/index'));
const DeliveryOrders = lazy(() => import('./pages/delivery-orders/index'));
const SalesReturns = lazy(() => import('./pages/sales-returns/index'));
const ArReceipts = lazy(() => import('./pages/ar-receipts/index'));
const CreditNotes = lazy(() => import('./pages/credit-notes/index'));

// Pipeline & Approvals
const PurchaseRequests = lazy(() => import('./pages/purchase-requests/index'));
const PurchaseOrders = lazy(() => import('./pages/purchase-orders/index'));
const GoodsReceipts = lazy(() => import('./pages/goods-receipts/index'));
const SupplierReturns = lazy(() => import('./pages/supplier-returns/index'));
const SupplierBills = lazy(() => import('./pages/supplier-bills/index'));
const ApPayments = lazy(() => import('./pages/ap-payments/index'));
const Pipelines = lazy(() => import('./pages/pipelines/index'));
const PipelineDashboard = lazy(
    () => import('./pages/pipeline-dashboard/index'),
);
const PipelineAuditTrail = lazy(
    () => import('./pages/pipeline-audit-trail/index'),
);
const ApprovalFlows = lazy(() => import('./pages/approval-flows/index'));
const ApprovalDelegations = lazy(
    () => import('./pages/approval-delegations/index'),
);
const ApprovalMonitoring = lazy(
    () => import('./pages/approval-monitoring/index'),
);
const ApprovalAuditTrail = lazy(
    () => import('./pages/approval-audit-trail/index'),
);
const SecurityLogs = lazy(() => import('./pages/security-logs/index'));
const AuditLogs = lazy(() => import('./pages/audit-logs/index'));
const MyApprovals = lazy(() => import('./pages/my-approvals/index'));
const VehicleLoanRequest = lazy(() => import('./pages/vehicle-loans/request'));
const VehicleLoanPickup = lazy(() => import('./pages/vehicle-loans/pickup'));
const VehicleLoanReturn = lazy(() => import('./pages/vehicle-loans/return'));
const VehicleLoanSecurity = lazy(
    () => import('./pages/vehicle-loans/security'),
);
const VehicleLoanDashboard = lazy(
    () => import('./pages/vehicle-loans/dashboard'),
);
const VehicleLoanDetail = lazy(() => import('./pages/vehicle-loans/detail'));
const VehicleLoanMy = lazy(() => import('./pages/vehicle-loans/my'));
const VehicleLoanQrCodes = lazy(() => import('./pages/vehicle-loans/qr-codes'));

// Users & Permissions
const Users = lazy(() => import('./pages/users/index'));
const Permissions = lazy(() => import('./pages/permissions/index'));

// Settings
const SettingsProfile = lazy(() => import('./pages/settings/profile'));
const SettingsPassword = lazy(() => import('./pages/settings/password'));
const SettingsAppearance = lazy(() => import('./pages/settings/appearance'));
const SettingsTwoFactor = lazy(() => import('./pages/settings/two-factor'));
const AdminSettings = lazy(() => import('./pages/admin-settings/index'));
const SettingsCustomFields = lazy(
    () => import('./pages/settings/custom-fields'),
);
const SettingsOmnichannelChannels = lazy(
    () => import('./pages/settings/omnichannel-channels'),
);
const SystemHealth = lazy(() => import('./pages/system-health/index'));

// Reports
const BalanceSheet = lazy(() => import('./pages/reports/balance-sheet/index'));
const CashFlow = lazy(() => import('./pages/reports/cash-flow/index'));
const Comparative = lazy(() => import('./pages/reports/comparative/index'));
const IncomeStatement = lazy(
    () => import('./pages/reports/income-statement/index'),
);
const ProfitLossByDepartment = lazy(
    () => import('./pages/reports/profit-loss-by-department/index'),
);
const TrialBalance = lazy(() => import('./pages/reports/trial-balance/index'));
const ConsolidationReport = lazy(
    () => import('./pages/reports/consolidation/index'),
);
const GeneralLedger = lazy(
    () => import('./pages/reports/general-ledger/index'),
);
const ReportAssetRegister = lazy(
    () => import('./pages/reports/assets/register/index'),
);
const ReportBookValueDepreciation = lazy(
    () => import('./pages/reports/book-value-depreciation/index'),
);
const ReportMaintenanceCost = lazy(
    () => import('./pages/reports/maintenance-cost/index'),
);
const ReportProjectProfitability = lazy(
    () => import('./pages/reports/project-profitability/index'),
);
const ReportPurchaseHistory = lazy(
    () => import('./pages/reports/purchase-history/index'),
);
const ReportPurchaseOrderStatus = lazy(
    () => import('./pages/reports/purchase-order-status/index'),
);
const ReportAssetStocktakeVariances = lazy(
    () => import('./pages/reports/asset-stocktake-variances/index'),
);
const ReportInventoryValuation = lazy(
    () => import('./pages/reports/inventory-valuation/index'),
);
const ReportInventoryStocktakeVariance = lazy(
    () => import('./pages/reports/inventory-stocktake-variance/index'),
);
const ReportStockMovement = lazy(
    () => import('./pages/reports/stock-movement/index'),
);
const ReportPivotBuilder = lazy(
    () => import('./pages/reports/pivot-builder/index'),
);
const ReportStockAdjustment = lazy(
    () => import('./pages/reports/stock-adjustment/index'),
);
const ReportGoodsReceipt = lazy(
    () => import('./pages/reports/goods-receipt/index'),
);
const ReportApAging = lazy(
    () => import('./pages/reports/ap-aging-report/index'),
);
const ReportApOutstanding = lazy(
    () => import('./pages/reports/ap-outstanding-report/index'),
);
const ReportApPaymentHistory = lazy(
    () => import('./pages/reports/ap-payment-history-report/index'),
);
const ReportArAging = lazy(
    () => import('./pages/reports/ar-aging-report/index'),
);
const ReportArOutstanding = lazy(
    () => import('./pages/reports/ar-outstanding-report/index'),
);
const ReportCustomerStatement = lazy(
    () => import('./pages/reports/customer-statement-report/index'),
);
const TrialBalanceDetailed = lazy(
    () => import('./pages/reports/trial-balance-detailed/index'),
);
const BusinessHealthCheckReport = lazy(
    () => import('./pages/reports/business-health-check/index'),
);
const BusinessHealthCheckDetail = lazy(
    () => import('./pages/reports/business-health-check/show'),
);
const UserGuide = lazy(() => import('./pages/user-guide/index'));
const AssistantPage = lazy(() => import('./pages/assistant/index'));

// Mobile App
const MobileAppReleases = lazy(
    () => import('./pages/mobile-app-releases/index'),
);
const MobileAppDownload = lazy(() => import('./pages/mobile-app/index'));

const Budgets = lazy(() => import('./pages/budgets/index'));
const ReportBudgetVariance = lazy(
    () => import('./pages/reports/budget-variance/index'),
);

// Helper to wrap protected routes
const P = ({ children }: { children: React.ReactNode }) => (
    <ProtectedRoute>{children}</ProtectedRoute>
);

export default function AppRoutes() {
    return (
        <Suspense fallback={<PageLoader />}>
            <Routes>
                {/* Guest-only routes */}
                <Route
                    path="/login"
                    element={
                        <GuestRoute>
                            <Login />
                        </GuestRoute>
                    }
                />
                <Route
                    path="/forgot-password"
                    element={
                        <GuestRoute>
                            <ForgotPassword />
                        </GuestRoute>
                    }
                />
                <Route
                    path="/reset-password"
                    element={
                        <GuestRoute>
                            <ResetPassword />
                        </GuestRoute>
                    }
                />
                <Route
                    path="/verify-email"
                    element={
                        <P>
                            <VerifyEmail />
                        </P>
                    }
                />
                <Route
                    path="/confirm-password"
                    element={
                        <P>
                            <ConfirmPassword />
                        </P>
                    }
                />
                <Route
                    path="/auth/social/callback"
                    element={<SocialCallback />}
                />

                <Route
                    path="/two-factor-challenge"
                    element={
                        <GuestRoute>
                            <TwoFactorChallenge />
                        </GuestRoute>
                    }
                />

                {/* Portal eksternal: token portal terpisah dari sesi staf.
                    Provider dipasang global di app.tsx; rute dibuat flat agar
                    kunci page-help-map (/portal/*) cocok dengan app-routes. */}
                <Route path="/portal/login" element={<PortalLogin />} />
                <Route path="/portal/customer" element={<PortalCustomer />} />
                <Route
                    path="/portal/vendor"
                    element={
                        <PortalRoute portalType="supplier">
                            <PortalVendor />
                        </PortalRoute>
                    }
                />

                {/* Dashboard */}
                <Route
                    path="/dashboard"
                    element={
                        <P>
                            <Dashboard />
                        </P>
                    }
                />

                {/* Master Data */}
                <Route
                    path="/branches"
                    element={
                        <P>
                            <Branches />
                        </P>
                    }
                />
                <Route
                    path="/companies"
                    element={
                        <P>
                            <Companies />
                        </P>
                    }
                />
                <Route
                    path="/departments"
                    element={
                        <P>
                            <Departments />
                        </P>
                    }
                />
                <Route
                    path="/positions"
                    element={
                        <P>
                            <Positions />
                        </P>
                    }
                />
                <Route
                    path="/employees"
                    element={
                        <P>
                            <Employees />
                        </P>
                    }
                />
                <Route
                    path="/hr/leaves"
                    element={
                        <P>
                            <HrLeaves />
                        </P>
                    }
                />
                <Route
                    path="/hr/recruitment/vacancies"
                    element={
                        <P>
                            <RecruitmentVacancies />
                        </P>
                    }
                />
                <Route
                    path="/hr/recruitment/applicants"
                    element={
                        <P>
                            <RecruitmentApplicants />
                        </P>
                    }
                />
                <Route
                    path="/hr/recruitment/offers"
                    element={
                        <P>
                            <RecruitmentOffers />
                        </P>
                    }
                />
                <Route
                    path="/ess"
                    element={
                        <P>
                            <HrEss />
                        </P>
                    }
                />
                <Route
                    path="/customers"
                    element={
                        <P>
                            <Customers />
                        </P>
                    }
                />
                <Route
                    path="/customer-categories"
                    element={
                        <P>
                            <CustomerCategories />
                        </P>
                    }
                />
                <Route
                    path="/suppliers"
                    element={
                        <P>
                            <Suppliers />
                        </P>
                    }
                />
                <Route
                    path="/hr/attendance"
                    element={
                        <P>
                            <HrAttendance />
                        </P>
                    }
                />
                <Route
                    path="/tax-rules"
                    element={
                        <P>
                            <TaxRules />
                        </P>
                    }
                />
                <Route
                    path="/tax-invoices"
                    element={
                        <P>
                            <TaxInvoices />
                        </P>
                    }
                />
                <Route
                    path="/withholding-tax-slips"
                    element={
                        <P>
                            <WithholdingTaxSlips />
                        </P>
                    }
                />
                <Route
                    path="/expense-categories"
                    element={
                        <P>
                            <ExpenseCategories />
                        </P>
                    }
                />
                <Route
                    path="/petty-cash"
                    element={
                        <P>
                            <PettyCash />
                        </P>
                    }
                />
                <Route
                    path="/cash-advances"
                    element={
                        <P>
                            <CashAdvances />
                        </P>
                    }
                />
                <Route
                    path="/cash-advances/:ulid"
                    element={
                        <P>
                            <CashAdvances />
                        </P>
                    }
                />
                <Route
                    path="/expense-claims"
                    element={
                        <P>
                            <ExpenseClaims />
                        </P>
                    }
                />
                <Route
                    path="/expense-claims/:ulid"
                    element={
                        <P>
                            <ExpenseClaims />
                        </P>
                    }
                />
                <Route
                    path="/coretax-exports"
                    element={
                        <P>
                            <CoretaxExports />
                        </P>
                    }
                />
                <Route
                    path="/reports/tax-reconciliation"
                    element={
                        <P>
                            <TaxReconciliationReport />
                        </P>
                    }
                />
                <Route
                    path="/supplier-categories"
                    element={
                        <P>
                            <SupplierCategories />
                        </P>
                    }
                />

                {/* Products & Inventory */}
                <Route
                    path="/products"
                    element={
                        <P>
                            <Products />
                        </P>
                    }
                />
                <Route
                    path="/product-categories"
                    element={
                        <P>
                            <ProductCategories />
                        </P>
                    }
                />
                <Route
                    path="/units"
                    element={
                        <P>
                            <Units />
                        </P>
                    }
                />
                <Route
                    path="/product-prices"
                    element={
                        <P>
                            <ProductPrices />
                        </P>
                    }
                />
                <Route
                    path="/document-sequences"
                    element={
                        <P>
                            <DocumentSequences />
                        </P>
                    }
                />
                <Route
                    path="/warehouses"
                    element={
                        <P>
                            <Warehouses />
                        </P>
                    }
                />
                <Route
                    path="/wms/locations"
                    element={
                        <P>
                            <WmsLocations />
                        </P>
                    }
                />
                <Route
                    path="/hrm/shift-patterns"
                    element={
                        <P>
                            <HrmShiftPatterns />
                        </P>
                    }
                />
                <Route
                    path="/hrm/shift-rotations"
                    element={
                        <P>
                            <HrmShiftRotations />
                        </P>
                    }
                />
                <Route
                    path="/hrm/shift-swaps"
                    element={
                        <P>
                            <HrmShiftSwaps />
                        </P>
                    }
                />
                <Route
                    path="/hrm/overtime-rules"
                    element={
                        <P>
                            <HrmOvertimeRules />
                        </P>
                    }
                />
                <Route
                    path="/hrm/appraisal-cycles"
                    element={
                        <P>
                            <HrmAppraisalCycles />
                        </P>
                    }
                />
                <Route
                    path="/hrm/kpi-indicators"
                    element={
                        <P>
                            <HrmKpiIndicators />
                        </P>
                    }
                />
                <Route
                    path="/hrm/employee-appraisals"
                    element={
                        <P>
                            <HrmEmployeeAppraisals />
                        </P>
                    }
                />
                <Route
                    path="/wms/pick-waves"
                    element={
                        <P>
                            <WmsPickWaves />
                        </P>
                    }
                />
                <Route
                    path="/wms/pick-waves/:waveUlid/pick-list"
                    element={
                        <P>
                            <WmsPickList />
                        </P>
                    }
                />
                <Route
                    path="/wms/pick-waves/:waveUlid/scan"
                    element={
                        <P>
                            <WmsPickScanner />
                        </P>
                    }
                />
                <Route
                    path="/reports/wms-bin-occupancy"
                    element={
                        <P>
                            <WmsBinOccupancy />
                        </P>
                    }
                />
                <Route
                    path="/stock-monitor"
                    element={
                        <P>
                            <StockMonitor />
                        </P>
                    }
                />
                <Route
                    path="/reorder-points"
                    element={
                        <P>
                            <ReorderPoints />
                        </P>
                    }
                />
                <Route
                    path="/landed-costs"
                    element={
                        <P>
                            <LandedCosts />
                        </P>
                    }
                />
                <Route
                    path="/product-lots"
                    element={
                        <P>
                            <ProductLots />
                        </P>
                    }
                />
                <Route
                    path="/product-serials"
                    element={
                        <P>
                            <ProductSerials />
                        </P>
                    }
                />
                <Route
                    path="/stock-transfers"
                    element={
                        <P>
                            <StockTransfers />
                        </P>
                    }
                />
                <Route
                    path="/stock-adjustments"
                    element={
                        <P>
                            <StockAdjustments />
                        </P>
                    }
                />
                <Route
                    path="/stock-movements"
                    element={
                        <P>
                            <StockMovements />
                        </P>
                    }
                />
                <Route
                    path="/inventory-stocktakes"
                    element={
                        <P>
                            <InventoryStocktakes />
                        </P>
                    }
                />

                {/* Assets */}
                <Route
                    path="/assets"
                    element={
                        <P>
                            <Assets />
                        </P>
                    }
                />
                <Route
                    path="/assets/:id"
                    element={
                        <P>
                            <AssetProfile />
                        </P>
                    }
                />
                <Route
                    path="/asset-categories"
                    element={
                        <P>
                            <AssetCategories />
                        </P>
                    }
                />
                <Route
                    path="/asset-models"
                    element={
                        <P>
                            <AssetModels />
                        </P>
                    }
                />
                <Route
                    path="/asset-locations"
                    element={
                        <P>
                            <AssetLocations />
                        </P>
                    }
                />
                <Route
                    path="/asset-maintenances"
                    element={
                        <P>
                            <AssetMaintenances />
                        </P>
                    }
                />
                <Route
                    path="/asset-movements"
                    element={
                        <P>
                            <AssetMovements />
                        </P>
                    }
                />
                <Route
                    path="/asset-stocktakes"
                    element={
                        <P>
                            <AssetStocktakes />
                        </P>
                    }
                />
                <Route
                    path="/asset-stocktakes/:id/perform"
                    element={
                        <P>
                            <AssetStocktakePerform />
                        </P>
                    }
                />
                <Route
                    path="/asset-depreciation-runs"
                    element={
                        <P>
                            <AssetDepreciationRuns />
                        </P>
                    }
                />
                <Route
                    path="/asset-dashboard"
                    element={
                        <P>
                            <AssetDashboard />
                        </P>
                    }
                />
                <Route
                    path="/financial-dashboard"
                    element={
                        <P>
                            <FinancialDashboard />
                        </P>
                    }
                />
                <Route
                    path="/aging-dashboard"
                    element={
                        <P>
                            <AgingDashboard />
                        </P>
                    }
                />

                {/* Accounting */}
                <Route
                    path="/accounts"
                    element={
                        <P>
                            <Accounts />
                        </P>
                    }
                />
                <Route
                    path="/account-mappings"
                    element={
                        <P>
                            <AccountMappings />
                        </P>
                    }
                />
                <Route
                    path="/coa-versions"
                    element={
                        <P>
                            <CoaVersions />
                        </P>
                    }
                />
                <Route
                    path="/fiscal-years"
                    element={
                        <P>
                            <FiscalYears />
                        </P>
                    }
                />
                <Route
                    path="/journal-entries"
                    element={
                        <P>
                            <JournalEntries />
                        </P>
                    }
                />
                <Route
                    path="/recurring-journals"
                    element={
                        <P>
                            <RecurringJournals />
                        </P>
                    }
                />
                <Route
                    path="/bank-reconciliations"
                    element={
                        <P>
                            <BankReconciliations />
                        </P>
                    }
                />
                <Route
                    path="/period-closings"
                    element={
                        <P>
                            <PeriodClosings />
                        </P>
                    }
                />
                <Route
                    path="/report-configurations"
                    element={
                        <P>
                            <ReportConfigurations />
                        </P>
                    }
                />
                <Route
                    path="/exchange-rates"
                    element={
                        <P>
                            <ExchangeRates />
                        </P>
                    }
                />
                <Route
                    path="/fx-revaluations"
                    element={
                        <P>
                            <FxRevaluations />
                        </P>
                    }
                />
                <Route
                    path="/accounting/intercompany"
                    element={
                        <P>
                            <Intercompany />
                        </P>
                    }
                />
                <Route
                    path="/hr/overtime"
                    element={
                        <P>
                            <HrOvertime />
                        </P>
                    }
                />
                <Route
                    path="/hr/payroll-runs"
                    element={
                        <P>
                            <HrPayrollRuns />
                        </P>
                    }
                />
                <Route
                    path="/hr/payroll-settings"
                    element={
                        <P>
                            <HrPayrollSettings />
                        </P>
                    }
                />
                <Route
                    path="/projects"
                    element={
                        <P>
                            <Projects />
                        </P>
                    }
                />
                <Route
                    path="/projects/timesheets"
                    element={
                        <P>
                            <ProjectTimesheets />
                        </P>
                    }
                />
                <Route
                    path="/projects/:ulid"
                    element={
                        <P>
                            <ProjectDetail />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/boms"
                    element={
                        <P>
                            <ManufacturingBoms />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/production-orders"
                    element={
                        <P>
                            <ManufacturingProductionOrders />
                        </P>
                    }
                />
                <Route
                    path="/subscriptions"
                    element={
                        <P>
                            <CustomerSubscriptions />
                        </P>
                    }
                />
                <Route
                    path="/subscriptions/plans"
                    element={
                        <P>
                            <SubscriptionPlans />
                        </P>
                    }
                />
                <Route
                    path="/subscriptions/billing-runs"
                    element={
                        <P>
                            <SubscriptionBillingRuns />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/mrp"
                    element={
                        <P>
                            <ManufacturingMrp />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/work-centers"
                    element={
                        <P>
                            <ManufacturingWorkCenters />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/bom-routings"
                    element={
                        <P>
                            <ManufacturingBomRoutings />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/crp"
                    element={
                        <P>
                            <ManufacturingCrp />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/qc-inspections"
                    element={
                        <P>
                            <ManufacturingQcInspections />
                        </P>
                    }
                />
                <Route
                    path="/manufacturing/subcontract-orders"
                    element={
                        <P>
                            <ManufacturingSubcontractOrders />
                        </P>
                    }
                />
                <Route
                    path="/reports/production-cost-variance"
                    element={
                        <P>
                            <ProductionCostVarianceReport />
                        </P>
                    }
                />
                <Route
                    path="/posting-journals"
                    element={
                        <P>
                            <PostingJournals />
                        </P>
                    }
                />

                {/* Sales (O2C) */}
                <Route
                    path="/sales-orders"
                    element={
                        <P>
                            <SalesOrders />
                        </P>
                    }
                />
                <Route
                    path="/delivery-orders"
                    element={
                        <P>
                            <DeliveryOrders />
                        </P>
                    }
                />
                <Route
                    path="/sales-returns"
                    element={
                        <P>
                            <SalesReturns />
                        </P>
                    }
                />
                <Route
                    path="/sales-quotations"
                    element={
                        <P>
                            <SalesQuotations />
                        </P>
                    }
                />

                {/* POS Retail (T6C-POS-PR12, #1268) */}
                <Route
                    path="/pos/terminals"
                    element={
                        <P>
                            <PosTerminals />
                        </P>
                    }
                />
                <Route
                    path="/pos/shifts"
                    element={
                        <P>
                            <PosShifts />
                        </P>
                    }
                />
                <Route
                    path="/pos/variances"
                    element={
                        <P>
                            <PosStockVariances />
                        </P>
                    }
                />

                {/* CRM (T2C-PR4, #1023) */}
                <Route
                    path="/crm-leads"
                    element={
                        <P>
                            <CrmLeads />
                        </P>
                    }
                />
                <Route
                    path="/crm-opportunities"
                    element={
                        <P>
                            <CrmOpportunities />
                        </P>
                    }
                />
                <Route
                    path="/crm/inbox"
                    element={
                        <P>
                            <CrmInbox />
                        </P>
                    }
                />
                <Route
                    path="/field-sales/visits"
                    element={
                        <P>
                            <FieldSalesVisits />
                        </P>
                    }
                />

                {/* Marketplace (T6C-MKT-PR3, #1462) */}
                <Route
                    path="/marketplace/connections"
                    element={
                        <P>
                            <MarketplaceConnections />
                        </P>
                    }
                />
                <Route
                    path="/marketplace/connections/:ulid"
                    element={
                        <P>
                            <MarketplaceConnectionDetail />
                        </P>
                    }
                />

                {/* AR Module (Accounts Receivable) */}
                <Route
                    path="/customer-invoices"
                    element={
                        <P>
                            <CustomerInvoices />
                        </P>
                    }
                />
                <Route
                    path="/ar-receipts"
                    element={
                        <P>
                            <ArReceipts />
                        </P>
                    }
                />
                <Route
                    path="/credit-notes"
                    element={
                        <P>
                            <CreditNotes />
                        </P>
                    }
                />

                {/* Pipeline & Approvals */}
                <Route
                    path="/purchase-requests"
                    element={
                        <P>
                            <PurchaseRequests />
                        </P>
                    }
                />
                <Route
                    path="/purchase-orders"
                    element={
                        <P>
                            <PurchaseOrders />
                        </P>
                    }
                />
                <Route
                    path="/goods-receipts"
                    element={
                        <P>
                            <GoodsReceipts />
                        </P>
                    }
                />
                <Route
                    path="/supplier-returns"
                    element={
                        <P>
                            <SupplierReturns />
                        </P>
                    }
                />
                <Route
                    path="/supplier-bills"
                    element={
                        <P>
                            <SupplierBills />
                        </P>
                    }
                />
                <Route
                    path="/ap-payments"
                    element={
                        <P>
                            <ApPayments />
                        </P>
                    }
                />
                <Route
                    path="/pipelines"
                    element={
                        <P>
                            <Pipelines />
                        </P>
                    }
                />
                <Route
                    path="/pipeline-dashboard"
                    element={
                        <P>
                            <PipelineDashboard />
                        </P>
                    }
                />
                <Route
                    path="/pipeline-audit-trail"
                    element={
                        <P>
                            <PipelineAuditTrail />
                        </P>
                    }
                />
                <Route
                    path="/approval-flows"
                    element={
                        <P>
                            <ApprovalFlows />
                        </P>
                    }
                />
                <Route
                    path="/approval-delegations"
                    element={
                        <P>
                            <ApprovalDelegations />
                        </P>
                    }
                />
                <Route
                    path="/approval-monitoring"
                    element={
                        <P>
                            <ApprovalMonitoring />
                        </P>
                    }
                />
                <Route
                    path="/approval-audit-trail"
                    element={
                        <P>
                            <ApprovalAuditTrail />
                        </P>
                    }
                />
                <Route
                    path="/security-logs"
                    element={
                        <P>
                            <SecurityLogs />
                        </P>
                    }
                />
                <Route
                    path="/audit-logs"
                    element={
                        <P>
                            <AuditLogs />
                        </P>
                    }
                />
                <Route
                    path="/my-approvals"
                    element={
                        <P>
                            <MyApprovals />
                        </P>
                    }
                />

                {/* Vehicle Loans */}
                <Route
                    path="/vehicle-loans/request"
                    element={
                        <P>
                            <VehicleLoanRequest />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/pickup"
                    element={
                        <P>
                            <VehicleLoanPickup />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/return"
                    element={
                        <P>
                            <VehicleLoanReturn />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/security"
                    element={
                        <P>
                            <VehicleLoanSecurity />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/dashboard"
                    element={
                        <P>
                            <VehicleLoanDashboard />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/my"
                    element={
                        <P>
                            <VehicleLoanMy />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/qr-codes"
                    element={
                        <P>
                            <VehicleLoanQrCodes />
                        </P>
                    }
                />
                <Route
                    path="/vehicle-loans/:id"
                    element={
                        <P>
                            <VehicleLoanDetail />
                        </P>
                    }
                />

                {/* Users & Permissions */}
                <Route
                    path="/users"
                    element={
                        <P>
                            <Users />
                        </P>
                    }
                />
                <Route
                    path="/permissions"
                    element={
                        <P>
                            <Permissions />
                        </P>
                    }
                />

                {/* Settings */}
                <Route
                    path="/settings/profile"
                    element={
                        <P>
                            <SettingsProfile />
                        </P>
                    }
                />
                <Route
                    path="/settings/password"
                    element={
                        <P>
                            <SettingsPassword />
                        </P>
                    }
                />
                <Route
                    path="/settings/appearance"
                    element={
                        <P>
                            <SettingsAppearance />
                        </P>
                    }
                />
                <Route
                    path="/settings/two-factor"
                    element={
                        <P>
                            <SettingsTwoFactor />
                        </P>
                    }
                />
                <Route
                    path="/settings/custom-fields"
                    element={
                        <P>
                            <SettingsCustomFields />
                        </P>
                    }
                />
                <Route
                    path="/settings/omnichannel-channels"
                    element={
                        <P>
                            <SettingsOmnichannelChannels />
                        </P>
                    }
                />
                <Route
                    path="/admin-settings"
                    element={
                        <P>
                            <AdminSettings />
                        </P>
                    }
                />
                <Route
                    path="/admin/api-keys"
                    element={
                        <P>
                            <ApiKeys />
                        </P>
                    }
                />
                <Route
                    path="/admin/payment-gateways"
                    element={
                        <P>
                            <PaymentGateways />
                        </P>
                    }
                />
                <Route
                    path="/portal-accounts"
                    element={
                        <P>
                            <PortalAccounts />
                        </P>
                    }
                />
                <Route
                    path="/admin/webhooks"
                    element={
                        <P>
                            <Webhooks />
                        </P>
                    }
                />
                <Route
                    path="/system-health"
                    element={
                        <P>
                            <SystemHealth />
                        </P>
                    }
                />

                {/* Reports */}
                <Route
                    path="/reports/balance-sheet"
                    element={
                        <P>
                            <BalanceSheet />
                        </P>
                    }
                />
                <Route
                    path="/reports/cash-flow"
                    element={
                        <P>
                            <CashFlow />
                        </P>
                    }
                />
                <Route
                    path="/reports/cash-flow-forecast"
                    element={
                        <P>
                            <CashFlowForecastReport />
                        </P>
                    }
                />
                <Route
                    path="/reports/comparative"
                    element={
                        <P>
                            <Comparative />
                        </P>
                    }
                />
                <Route
                    path="/reports/income-statement"
                    element={
                        <P>
                            <IncomeStatement />
                        </P>
                    }
                />
                <Route
                    path="/reports/profit-loss-by-department"
                    element={
                        <P>
                            <ProfitLossByDepartment />
                        </P>
                    }
                />
                <Route
                    path="/reports/trial-balance"
                    element={
                        <P>
                            <TrialBalance />
                        </P>
                    }
                />
                <Route
                    path="/reports/consolidation"
                    element={
                        <P>
                            <ConsolidationReport />
                        </P>
                    }
                />
                <Route
                    path="/reports/general-ledger"
                    element={
                        <P>
                            <GeneralLedger />
                        </P>
                    }
                />
                <Route
                    path="/reports/assets/register"
                    element={
                        <P>
                            <ReportAssetRegister />
                        </P>
                    }
                />
                <Route
                    path="/reports/book-value-depreciation"
                    element={
                        <P>
                            <ReportBookValueDepreciation />
                        </P>
                    }
                />
                <Route
                    path="/reports/maintenance-cost"
                    element={
                        <P>
                            <ReportMaintenanceCost />
                        </P>
                    }
                />
                <Route
                    path="/reports/project-profitability"
                    element={
                        <P>
                            <ReportProjectProfitability />
                        </P>
                    }
                />
                <Route
                    path="/reports/asset-stocktake-variances"
                    element={
                        <P>
                            <ReportAssetStocktakeVariances />
                        </P>
                    }
                />
                <Route
                    path="/reports/inventory-valuation"
                    element={
                        <P>
                            <ReportInventoryValuation />
                        </P>
                    }
                />
                <Route
                    path="/reports/inventory-stocktake-variance"
                    element={
                        <P>
                            <ReportInventoryStocktakeVariance />
                        </P>
                    }
                />
                <Route
                    path="/reports/purchase-history"
                    element={
                        <P>
                            <ReportPurchaseHistory />
                        </P>
                    }
                />
                <Route
                    path="/reports/purchase-order-status"
                    element={
                        <P>
                            <ReportPurchaseOrderStatus />
                        </P>
                    }
                />
                <Route
                    path="/reports/stock-movement"
                    element={
                        <P>
                            <ReportStockMovement />
                        </P>
                    }
                />
                <Route
                    path="/reports/pivot-builder"
                    element={
                        <P>
                            <ReportPivotBuilder />
                        </P>
                    }
                />
                <Route
                    path="/reports/stock-adjustment"
                    element={
                        <P>
                            <ReportStockAdjustment />
                        </P>
                    }
                />
                <Route
                    path="/reports/goods-receipt"
                    element={
                        <P>
                            <ReportGoodsReceipt />
                        </P>
                    }
                />
                <Route
                    path="/reports/ap-aging"
                    element={
                        <P>
                            <ReportApAging />
                        </P>
                    }
                />
                <Route
                    path="/reports/ap-outstanding"
                    element={
                        <P>
                            <ReportApOutstanding />
                        </P>
                    }
                />
                <Route
                    path="/reports/ap-payment-history"
                    element={
                        <P>
                            <ReportApPaymentHistory />
                        </P>
                    }
                />
                <Route
                    path="/reports/ar-aging"
                    element={
                        <P>
                            <ReportArAging />
                        </P>
                    }
                />
                <Route
                    path="/reports/ar-outstanding"
                    element={
                        <P>
                            <ReportArOutstanding />
                        </P>
                    }
                />
                <Route
                    path="/reports/customer-statement"
                    element={
                        <P>
                            <ReportCustomerStatement />
                        </P>
                    }
                />
                <Route
                    path="/reports/trial-balance-detailed"
                    element={
                        <P>
                            <TrialBalanceDetailed />
                        </P>
                    }
                />

                <Route
                    path="/reports/business-health-check"
                    element={
                        <P>
                            <BusinessHealthCheckReport />
                        </P>
                    }
                />
                <Route
                    path="/reports/business-health-check/:ulid"
                    element={
                        <P>
                            <BusinessHealthCheckDetail />
                        </P>
                    }
                />

                <Route
                    path="/budgets"
                    element={
                        <P>
                            <Budgets />
                        </P>
                    }
                />
                <Route
                    path="/reports/budget-variance"
                    element={
                        <P>
                            <ReportBudgetVariance />
                        </P>
                    }
                />

                {/* User Guide */}
                <Route
                    path="/user-guide"
                    element={
                        <P>
                            <UserGuide />
                        </P>
                    }
                />

                {/* Asisten AI (izin assistant.use dijaga di halaman & API) */}
                <Route
                    path="/assistant"
                    element={
                        <P>
                            <AssistantPage />
                        </P>
                    }
                />

                {/* Mobile App */}
                <Route
                    path="/mobile-app-releases"
                    element={
                        <P>
                            <MobileAppReleases />
                        </P>
                    }
                />
                <Route
                    path="/mobile-app"
                    element={
                        <P>
                            <MobileAppDownload />
                        </P>
                    }
                />

                {/* Drop-in routes from resources/js/route-modules/modules/*.tsx */}
                {renderModuleRoutes()}

                {/* Root & fallback */}
                <Route
                    path="/"
                    element={<Navigate to="/dashboard" replace />}
                />
                <Route
                    path="*"
                    element={<Navigate to="/dashboard" replace />}
                />
            </Routes>
        </Suspense>
    );
}
