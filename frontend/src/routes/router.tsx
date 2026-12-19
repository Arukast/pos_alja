import { createBrowserRouter, Navigate } from 'react-router';

import { RequireAuth, RequireRole, RoleRedirect } from '../auth/RequireAuth';
import { AppShell } from '../components/AppShell';
import { CashierDashboardPage } from '../features/cashier/CashierDashboardPage';
import { CashierExpensesPage } from '../features/cashier/CashierExpensesPage';
import { CashierPaymentsPage } from '../features/cashier/CashierPaymentsPage';
import { CashierPickupPage } from '../features/cashier/CashierPickupPage';
import { CashierShiftPage } from '../features/cashier/CashierShiftPage';
import { DesignerDashboardPage } from '../features/designer/DesignerDashboardPage';
import { DesignerEditOrderPage } from '../features/designer/DesignerEditOrderPage';
import { DesignQueuePage } from '../features/designer/DesignQueuePage';
import { CustomerManagementPage } from '../features/customers/CustomerManagementPage';
import { DesignerNewOrderPage } from '../features/designer/DesignerNewOrderPage';
import { DesignerOrdersPage } from '../features/designer/DesignerOrdersPage';
import { NotFoundPage } from '../features/errors/NotFoundPage';
import { OrdersPage } from '../features/orders/OrdersPage';
import { OutsourceQueuePage } from '../features/outsource/OutsourceQueuePage';
import { InventoryValuationPage } from '../features/inventory/InventoryValuationPage';
import { StockOpnameDetailPage } from '../features/opnames/StockOpnameDetailPage';
import { StockOpnamesPage } from '../features/opnames/StockOpnamesPage';
import { StockLedgersPage } from '../features/stockLedgers/StockLedgersPage';
import { SuppliersPage } from '../features/suppliers/SuppliersPage';
import { StockTransfersPage } from '../features/transfers/StockTransfersPage';
import {
    BranchesPage,
    OwnerAttributesPage,
    OwnerCategoriesPage,
    OwnerMaterialsPage,
    OwnerProductsPage,
    OwnerUsersPage,
} from '../features/owner/AdminPages';
import { AuditPage } from '../features/owner/AuditPage';
import { BackupPage } from '../features/owner/BackupPage';
import { BaseCostPage } from '../features/owner/BaseCostPage';
import { ExpensesPage } from '../features/owner/ExpensesPage';
import { GrossRevenuePage } from '../features/owner/GrossRevenuePage';
import { NetProfitPage } from '../features/owner/NetProfitPage';
import { OwnerDashboardPage } from '../features/owner/OwnerDashboardPage';
import {
    ManagerCategoriesPage,
    ManagerFinishingPage,
    ManagerMaterialsPage,
    ManagerProductsPage,
    ManagerUsersPage,
} from '../features/manager/AdminPages';
import { BranchSettingsPage } from '../features/manager/BranchSettingsPage';
import { ManagerDashboardPage } from '../features/manager/ManagerDashboardPage';
import { ProfilePage } from '../features/profile/ProfilePage';
import { ProductionDashboardPage } from '../features/production/ProductionDashboardPage';
import { ProductionMaterialsPage } from '../features/production/ProductionMaterialsPage';
import { ProductionQueuePage } from '../features/production/ProductionQueuePage';
import { ProductionWastePage } from '../features/production/ProductionWastePage';
import { PurchasesPage } from '../features/purchases/PurchasesPage';
import { CashflowPage } from '../features/reports/CashflowPage';
import { LeaderboardPage } from '../features/reports/LeaderboardPage';
import { ReceivablesAgingPage } from '../features/reports/ReceivablesAgingPage';
import { WasteReportPage } from '../features/reports/WasteReportPage';
import { ReceiptPage } from '../features/print/ReceiptPage';
import { TicketPage } from '../features/print/TicketPage';
import { ShiftHistoryPage } from '../features/shifts/ShiftHistoryPage';
import { LoginPage } from '../features/auth/LoginPage';
import { LegacyDashboardRedirect } from './legacy';

export const router = createBrowserRouter([
    { path: '/login', element: <LoginPage /> },
    {
        element: <RequireAuth />,
        children: [
            { path: 'orders/:id/ticket', element: <TicketPage /> },
            {
                path: 'orders/:id/receipt',
                element: <RequireRole roles={['owner', 'manager', 'cashier']} />,
                children: [{ index: true, element: <ReceiptPage /> }],
            },
            {
                element: <AppShell />,
                children: [
                    { index: true, element: <RoleRedirect /> },
                    { path: 'profile', element: <ProfilePage /> },
                    { path: 'dashboard', element: <LegacyDashboardRedirect /> },
                    {
                        path: 'customers',
                        element: (
                            <RequireRole roles={['owner', 'manager', 'designer', 'cashier']} />
                        ),
                        children: [{ index: true, element: <CustomerManagementPage /> }],
                    },
                    {
                        path: 'owner',
                        element: <RequireRole roles={['owner']} />,
                        children: [
                            { index: true, element: <OwnerDashboardPage /> },
                            { path: 'revenue', element: <GrossRevenuePage /> },
                            { path: 'base-cost', element: <BaseCostPage /> },
                            { path: 'net-profit', element: <NetProfitPage /> },
                            { path: 'expenses', element: <ExpensesPage /> },
                            { path: 'cashflow', element: <CashflowPage /> },
                            { path: 'receivables', element: <ReceivablesAgingPage /> },
                            { path: 'waste', element: <WasteReportPage /> },
                            { path: 'leaderboard', element: <LeaderboardPage /> },
                            { path: 'audit', element: <AuditPage /> },
                            { path: 'orders', element: <OrdersPage /> },
                            { path: 'outsource', element: <OutsourceQueuePage /> },
                            { path: 'shifts', element: <ShiftHistoryPage /> },
                            { path: 'backups', element: <BackupPage /> },
                            { path: 'users', element: <OwnerUsersPage /> },
                            { path: 'branches', element: <BranchesPage /> },
                            { path: 'categories', element: <OwnerCategoriesPage /> },
                            { path: 'products', element: <OwnerProductsPage /> },
                            { path: 'attributes', element: <OwnerAttributesPage /> },
                            { path: 'materials', element: <OwnerMaterialsPage /> },
                            {
                                path: 'quantity-tiers',
                                element: <Navigate to="/owner/products" replace />,
                            },
                            { path: 'purchases', element: <PurchasesPage /> },
                            { path: 'suppliers', element: <SuppliersPage /> },
                            { path: 'ledgers', element: <StockLedgersPage /> },
                            { path: 'stock-transfers', element: <StockTransfersPage /> },
                            { path: 'stock-opnames', element: <StockOpnamesPage /> },
                            { path: 'stock-opnames/:id', element: <StockOpnameDetailPage /> },
                            {
                                path: 'inventory-valuation',
                                element: <InventoryValuationPage />,
                            },
                        ],
                    },
                    {
                        path: 'manager',
                        element: <RequireRole roles={['manager']} />,
                        children: [
                            { index: true, element: <ManagerDashboardPage /> },
                            { path: 'revenue', element: <GrossRevenuePage /> },
                            { path: 'base-cost', element: <BaseCostPage /> },
                            { path: 'net-profit', element: <NetProfitPage /> },
                            { path: 'expenses', element: <ExpensesPage /> },
                            { path: 'cashflow', element: <CashflowPage /> },
                            { path: 'receivables', element: <ReceivablesAgingPage /> },
                            { path: 'waste', element: <WasteReportPage /> },
                            { path: 'audit', element: <AuditPage /> },
                            { path: 'orders', element: <OrdersPage /> },
                            { path: 'outsource', element: <OutsourceQueuePage /> },
                            { path: 'shifts', element: <ShiftHistoryPage /> },
                            { path: 'materials', element: <ManagerMaterialsPage /> },
                            { path: 'purchases', element: <PurchasesPage /> },
                            { path: 'suppliers', element: <SuppliersPage /> },
                            { path: 'ledgers', element: <StockLedgersPage /> },
                            { path: 'stock-transfers', element: <StockTransfersPage /> },
                            { path: 'stock-opnames', element: <StockOpnamesPage /> },
                            { path: 'stock-opnames/:id', element: <StockOpnameDetailPage /> },
                            {
                                path: 'inventory-valuation',
                                element: <InventoryValuationPage />,
                            },
                            { path: 'finishing', element: <ManagerFinishingPage /> },
                            { path: 'branch-settings', element: <BranchSettingsPage /> },
                            {
                                path: 'pricing',
                                element: <Navigate to="/manager/products" replace />,
                            },
                            {
                                path: 'quantity-tiers',
                                element: <Navigate to="/manager/products" replace />,
                            },
                            { path: 'leaderboard', element: <LeaderboardPage /> },
                            { path: 'users', element: <ManagerUsersPage /> },
                            { path: 'categories', element: <ManagerCategoriesPage /> },
                            { path: 'products', element: <ManagerProductsPage /> },
                        ],
                    },
                    {
                        path: 'cashier',
                        element: <RequireRole roles={['cashier']} />,
                        children: [
                            { index: true, element: <CashierDashboardPage /> },
                            { path: 'payments', element: <CashierPaymentsPage /> },
                            { path: 'pickup', element: <CashierPickupPage /> },
                            { path: 'expenses', element: <CashierExpensesPage /> },
                            { path: 'shift', element: <CashierShiftPage /> },
                        ],
                    },
                    {
                        path: 'designer/designs',
                        element: <RequireRole roles={['designer', 'manager', 'owner']} />,
                        children: [{ index: true, element: <DesignQueuePage /> }],
                    },
                    {
                        path: 'designer',
                        element: <RequireRole roles={['designer']} />,
                        children: [
                            { index: true, element: <DesignerDashboardPage /> },
                            { path: 'new-order', element: <DesignerNewOrderPage /> },
                            { path: 'orders', element: <DesignerOrdersPage /> },
                            { path: 'orders/:id/edit', element: <DesignerEditOrderPage /> },
                        ],
                    },
                    {
                        path: 'production',
                        element: <RequireRole roles={['production']} />,
                        children: [
                            { index: true, element: <ProductionDashboardPage /> },
                            { path: 'materials', element: <ProductionMaterialsPage /> },
                            { path: 'queue', element: <ProductionQueuePage /> },
                            { path: 'waste', element: <ProductionWastePage /> },
                        ],
                    },
                ],
            },
        ],
    },
    { path: '*', element: <NotFoundPage /> },
]);
