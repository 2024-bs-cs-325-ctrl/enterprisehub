-- =============================================================================
-- EnterpriseHub — indexes.sql
-- Performance (secondary) indexes. Run after schema.sql.
--
-- schema.sql already declares every PRIMARY KEY, every UNIQUE constraint and
-- the indexes InnoDB needs for foreign keys. This file holds the ADDITIONAL
-- composite indexes that serve list pages, dashboards and reports. They are
-- kept separate so they can be dropped and re-created to demonstrate their
-- effect with EXPLAIN (see docs, Phase 8).
--
-- Design rules
--   1. Every index leads with tenant_id → one tenant's rows form one contiguous
--      index range (tenant isolation + performance).
--   2. Column order: equality filters → range filter → sort column.
--   3. Where cheap, add the selected columns so the index is COVERING
--      (EXPLAIN shows "Using index": no table lookups).
-- =============================================================================

USE enterprisehub;

-- ---------------------------------------------------------------- identity ---
-- active users of a tenant (user management list, plan limit check)
CREATE INDEX idx_users_tenant_status        ON users (tenant_id, status, name);

-- -------------------------------------------------------------------- HR -----
-- employees of a department filtered by status (HR list, payroll run)
CREATE INDEX idx_employees_dept_status      ON employees (tenant_id, department_id, status);
-- default HR list: active employees ordered by name
CREATE INDEX idx_employees_status_name      ON employees (tenant_id, status, last_name, first_name);
-- daily attendance board / monthly attendance aggregation for payroll
CREATE INDEX idx_attendance_date_status     ON attendance (tenant_id, attendance_date, status);
-- pending leave approvals, leave calendar
CREATE INDEX idx_leave_requests_status_date ON leave_requests (tenant_id, status, start_date);

-- ------------------------------------------------------------- inventory -----
-- product list: active products by name
CREATE INDEX idx_products_active_name       ON products (tenant_id, is_active, name);
-- movement history of one product in one warehouse, newest first
CREATE INDEX idx_stock_mov_item_date        ON stock_movements (tenant_id, product_id, warehouse_id, created_at);
-- movement report for a date range
CREATE INDEX idx_stock_mov_date             ON stock_movements (tenant_id, created_at, movement_type);
-- stock per warehouse (covering: warehouse screen reads only these columns)
CREATE INDEX idx_stock_levels_wh_cover      ON stock_levels (tenant_id, warehouse_id, product_id, quantity);
-- transfer list filtered by status
CREATE INDEX idx_stock_transfers_status     ON stock_transfers (tenant_id, status, transfer_date);
-- adjustment register by date
CREATE INDEX idx_stock_adj_date             ON stock_adjustments (tenant_id, created_at);

-- ----------------------------------------------------------------- sales -----
-- order list by status and date; monthly sales aggregation
CREATE INDEX idx_sales_orders_status_date   ON sales_orders (tenant_id, status, order_date);
-- customer sales history
CREATE INDEX idx_sales_orders_cust_date     ON sales_orders (tenant_id, customer_id, order_date);
-- top-selling products (covering: product, order, qty, value)
CREATE INDEX idx_so_items_product_cover     ON sales_order_items (tenant_id, product_id, sales_order_id, quantity, line_total);
-- invoices by date (revenue reports, ageing)
CREATE INDEX idx_invoices_date_status       ON invoices (tenant_id, invoice_date, status);
-- cash-received report
CREATE INDEX idx_customer_payments_date     ON customer_payments (tenant_id, payment_date);

-- ----------------------------------------------------------- procurement -----
CREATE INDEX idx_purchase_requests_status   ON purchase_requests (tenant_id, status, request_date);
CREATE INDEX idx_purchase_orders_status     ON purchase_orders (tenant_id, status, order_date);
CREATE INDEX idx_purchase_orders_supplier   ON purchase_orders (tenant_id, supplier_id, order_date);
CREATE INDEX idx_goods_receipts_date        ON goods_receipts (tenant_id, received_date);
-- payables due (AP ageing)
CREATE INDEX idx_supplier_invoices_due      ON supplier_invoices (tenant_id, status, due_date);
CREATE INDEX idx_supplier_payments_date     ON supplier_payments (tenant_id, payment_date);

-- --------------------------------------------------------------- finance -----
-- posted entries in a period (ledger, P&L, balance sheet)
CREATE INDEX idx_journal_entries_status_date ON journal_entries (tenant_id, status, entry_date);
-- account balances / trial balance (covering: no table lookups for amounts)
CREATE INDEX idx_journal_lines_acct_cover   ON journal_lines (tenant_id, account_id, journal_entry_id, debit, credit);
-- income / expense register
CREATE INDEX idx_fin_txn_type_date          ON financial_transactions (tenant_id, txn_type, txn_date);

-- --------------------------------------------------------------- platform ----
-- super-admin activity monitor (platform-wide, newest first)
CREATE INDEX idx_activity_created           ON activity_logs (created_at);
