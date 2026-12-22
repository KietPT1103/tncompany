-- Chạy trong MariaDB sau khi chọn database của ứng dụng.
-- Chỉ đọc dữ liệu và đặt biến trong phiên. Không tạo hay sửa index.
-- Mặc định dùng quầy cafe, 7 ngày kết thúc hôm qua theo giờ máy chủ.
-- Để đổi quầy, thay tất cả 'cafe' bằng mã quầy cần kiểm tra.
-- Để đổi ngày, thay biểu thức sau dấu = ở dòng kế bằng 'YYYY-MM-DD'.
SET @audit_day = CURDATE() - INTERVAL 1 DAY;
SET @audit_from = @audit_day - INTERVAL 6 DAY;
SET @audit_until = @audit_day + INTERVAL 1 DAY;
SET @audit_end = @audit_until - INTERVAL 1 SECOND;
SELECT DATABASE() AS db_name, VERSION() AS db_version, 'cafe' AS store_id,
       @audit_from AS first_day, @audit_day AS last_day;

-- Thứ tự cột trong mỗi index và số dòng ước tính. Bảng chưa cài sẽ không hiện.
SELECT t.table_name, t.table_rows AS approx_rows, s.index_name,
       GROUP_CONCAT(CONCAT(s.column_name, IFNULL(CONCAT('(',s.sub_part,')'),''))
                    ORDER BY s.seq_in_index SEPARATOR ', ') AS indexed_columns
FROM information_schema.tables t
LEFT JOIN information_schema.statistics s
  ON s.table_schema=t.table_schema AND s.table_name=t.table_name
WHERE t.table_schema=DATABASE() AND t.table_name IN (
    'bills','bill_items','bill_surcharges','cash_vouchers','cashier_shifts',
    'takeaway_shift_sessions','takeaway_business_cycles','bill_recipe_snapshots',
    'products','categories','product_components','product_ingredients','ingredients',
    'inventory_receipts','inventory_receipt_items','inventory_receipt_images','suppliers',
    'inventory_issues','inventory_issue_items','inventory_checks','inventory_check_items',
    'inventory_prepared_transfers','inventory_counter_counts','inventory_prepared_counts',
    'preparation_receipts','preparation_receipt_items','inventory_consumptions',
    'invoice_entries','invoice_entry_items','invoice_entry_evidences',
    'bar_print_jobs','bar_print_job_items','kitchen_print_jobs','live_orders',
    'payrolls','payroll_entries','reports','report_details','activity_logs','api_request_metrics'
)
GROUP BY t.table_name,t.table_rows,s.index_name
ORDER BY t.table_rows DESC,t.table_name,s.index_name;

-- Chọn một ca có hóa đơn, không in mã ca hoặc nội dung hóa đơn.
SET @audit_shift = (
    SELECT shift_id FROM bills
    WHERE store_id='cafe' AND created_at>=@audit_from AND created_at<@audit_until
      AND shift_id IS NOT NULL AND shift_id<>''
    ORDER BY created_at DESC,id DESC LIMIT 1
);
SELECT IF(@audit_shift IS NULL,'NO SHIFT - change store/day and rerun','OK') AS shift_sample;

SELECT '01 - bills by date' AS test;
EXPLAIN SELECT * FROM bills
WHERE store_id='cafe' AND created_at>=@audit_from AND created_at<=@audit_end
ORDER BY created_at DESC,id DESC LIMIT 2000;

-- Bỏ qua 02-04 nếu shift_sample báo NO SHIFT.
SELECT '02 - bills by shift' AS test;
EXPLAIN SELECT * FROM bills
WHERE store_id='cafe' AND shift_id=@audit_shift
ORDER BY created_at DESC,id DESC LIMIT 2000;

SELECT '03 - vouchers by shift, including receipt joins' AS test;
EXPLAIN SELECT v.*,r.receipt_code,r.receipt_date,r.total_amount,p.supplier_name,
               src.shift_type,src.opened_at,dst.shift_type,dst.opened_at
FROM cash_vouchers v
LEFT JOIN cashier_shifts src ON src.id=v.source_shift_id AND src.store_id=v.store_id
LEFT JOIN cashier_shifts dst ON dst.id=v.shift_id AND dst.store_id=v.store_id
LEFT JOIN inventory_receipts r ON r.id COLLATE utf8mb4_unicode_ci=v.inventory_receipt_id COLLATE utf8mb4_unicode_ci
LEFT JOIN suppliers p ON p.id COLLATE utf8mb4_unicode_ci=r.supplier_id COLLATE utf8mb4_unicode_ci
WHERE v.store_id='cafe' AND v.cancelled_at IS NULL AND v.shift_id=@audit_shift
ORDER BY v.happened_at DESC,v.id DESC LIMIT 2000;

SELECT '04 - voucher filter including transfers, one sample shift' AS test;
EXPLAIN SELECT * FROM cash_vouchers
WHERE store_id='cafe' AND cancelled_at IS NULL
  AND (shift_id=@audit_shift OR source_shift_id=@audit_shift)
ORDER BY happened_at DESC,id DESC LIMIT 2000;

SELECT '05 - voucher filter by date' AS test;
EXPLAIN SELECT * FROM cash_vouchers
WHERE store_id='cafe' AND cancelled_at IS NULL
  AND happened_at>=@audit_from AND happened_at<=@audit_end
ORDER BY happened_at DESC,id DESC LIMIT 2000;

SELECT '06 - revenue by shift opening time' AS test;
EXPLAIN SELECT * FROM cashier_shifts
WHERE store_id='cafe' AND opened_at>=@audit_from AND opened_at<@audit_until
ORDER BY opened_at,id;

SELECT '07 - inventory, current date filter' AS test;
EXPLAIN SELECT bi.menu_id,MAX(bi.name),SUM(bi.quantity)
FROM bill_items bi JOIN bills b ON b.id=bi.bill_id
WHERE b.store_id='cafe' AND b.status='completed'
  AND DATE(b.created_at) BETWEEN @audit_from AND @audit_day
GROUP BY bi.menu_id;

SELECT '08 - inventory, equivalent range for comparison' AS test;
EXPLAIN SELECT bi.menu_id,MAX(bi.name),SUM(bi.quantity)
FROM bill_items bi JOIN bills b ON b.id=bi.bill_id
WHERE b.store_id='cafe' AND b.status='completed'
  AND b.created_at>=@audit_from AND b.created_at<@audit_until
GROUP BY bi.menu_id;

SELECT '09 - internal invoices across stores' AS test;
EXPLAIN SELECT * FROM invoice_entries
WHERE invoice_scope='internal' AND invoice_date BETWEEN @audit_from AND @audit_day
ORDER BY invoice_date DESC,created_at DESC LIMIT 25;

SELECT '10 - bar board' AS test;
EXPLAIN SELECT j.*,COALESCE((SELECT cashier_name FROM bills WHERE id=j.bill_id LIMIT 1),'') AS created_by_name
FROM bar_print_jobs j WHERE j.store_id='cafe' AND j.workflow_status<>'collected'
  AND j.created_at>=@audit_day AND j.created_at<@audit_until
ORDER BY j.created_at,j.id;

-- 11-12 cần cả hai bảng takeaway_* trong danh sách index ở trên.
SELECT '11 - overview and daily reports by business day' AS test;
EXPLAIN SELECT s.* FROM cashier_shifts s
LEFT JOIN takeaway_shift_sessions t ON t.shift_id=s.id AND t.store_id=s.store_id
LEFT JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=s.store_id
WHERE s.store_id='cafe'
  AND CASE WHEN t.shift_number=1 THEN 'shift_1' WHEN t.shift_number=2 THEN 'shift_2'
           WHEN t.shift_number=3 THEN 'shift_3' ELSE s.shift_type END='shift_1'
  AND COALESCE(c.business_date,s.opened_at)>=DATE_FORMAT(@audit_from,'%Y-%m-%d')
  AND COALESCE(c.business_date,s.opened_at)<=DATE_FORMAT(@audit_end,'%Y-%m-%d %H:%i:%s')
ORDER BY s.opened_at;

SELECT '12 - bills by business day for takeaway stores only' AS test;
EXPLAIN SELECT * FROM bills b
WHERE b.store_id='cafe' AND b.status<>'cancelled'
  AND COALESCE((SELECT c.business_date FROM takeaway_shift_sessions t
                JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=t.store_id
                WHERE t.shift_id=b.shift_id AND t.store_id=b.store_id),DATE(b.created_at))>=DATE_FORMAT(@audit_from,'%Y-%m-%d')
  AND COALESCE((SELECT c.business_date FROM takeaway_shift_sessions t
                JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=t.store_id
                WHERE t.shift_id=b.shift_id AND t.store_id=b.store_id),DATE(b.created_at))<=DATE_FORMAT(@audit_day,'%Y-%m-%d')
ORDER BY b.created_at DESC,b.id DESC LIMIT 2000;

-- Tùy chọn nếu api_request_metrics có dữ liệu. Thời gian này tính cả xử lý PHP.
-- SELECT route,COUNT(*) AS requests,ROUND(AVG(duration_ms)) AS avg_ms,
--        SUM(duration_ms>2000) AS over_2s,SUM(duration_ms) AS total_ms
-- FROM api_request_metrics
-- WHERE method='GET' AND recorded_at>=NOW()-INTERVAL 1 HOUR
-- GROUP BY route ORDER BY total_ms DESC LIMIT 15;
