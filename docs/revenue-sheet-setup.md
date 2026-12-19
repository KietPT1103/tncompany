# Sheet doanh thu theo quầy và tháng

## Thiết lập máy chủ

1. Dùng tài khoản dịch vụ Google hiện có của chức năng bảng lương. Bật Google Sheets API trong Google Cloud.
2. Đặt `PAYROLL_GOOGLE_CREDENTIALS` là đường dẫn tuyệt đối đến tệp JSON của tài khoản dịch vụ. Giữ khóa ngoài thư mục public và Git. PHP cần cURL và OpenSSL. Không đưa khóa lên trình duyệt.
3. Cài tác vụ tự động mỗi phút (thay đường dẫn bằng thư mục triển khai thực tế):

   ```cron
   * * * * * /usr/bin/php /path/to/app/public/api/_cli/revenue-sheets-worker.php >> /path/to/log/revenue-sheets.log 2>&1
   ```

   Trên Windows, dùng Task Scheduler chạy `php.exe` với đối số đường dẫn tuyệt đối tới `public/api/_cli/revenue-sheets-worker.php`, lặp mỗi phút. Dùng cùng biến môi trường và cấu hình DB với API web. Nếu dùng cấu hình local, đặt `APP_ENV=local` cho tác vụ.

4. Các bảng `revenue_sheet_configs` và `revenue_sheet_days` được tạo tự động khi mở trang hoặc chạy worker. Không cần sửa dữ liệu ca cũ.

## Liên kết Sheet

- Đăng nhập admin, vào **Quản trị → Sheet doanh thu** (`/admin/revenue-sheets`).
- Chọn quầy, tháng, dán link Google Sheets và nhập đúng tên tab ở thanh phía dưới Sheet.
- Chia sẻ file với email tài khoản dịch vụ hiển thị trên trang, quyền **Người chỉnh sửa**.
- Một quầy/tháng có một tab riêng; cùng một file có thể chứa nhiều tab. Không dùng cùng tab cho quầy hoặc tháng khác.
- Dòng 1, A:G theo thứ tự: `Date`, `Doanh thu máy`, `Chuyển khoản`, `Chi`, `Thu`, `Tiền dư`, `Tiền bàn giao`.
- Điền sẵn mỗi ngày vào cột A (giá trị ngày Google Sheets hoặc văn bản `dd/mm/yyyy` / `yyyy-mm-dd`). Mỗi ngày chỉ xuất hiện một lần. Giới hạn đọc 5.000 dòng đầu.
- Giữ công thức cột G và bảng tổng hợp bên phải. Ví dụ công thức bàn giao ở G2: `=B2-C2-D2+E2+F2`. Định dạng tiền do Sheet quản lý; ứng dụng ghi số, không ghi chuỗi có ký hiệu đ.
- Bật đồng bộ rồi **Lưu cấu hình**. Nút **Đồng bộ tháng** ghi lại toàn bộ ngày đã chốt trong tháng, kể cả số liệu không đổi. Nút **Tải lại** chỉ đọc trạng thái.

## Quy tắc số liệu

- B: tổng bill hợp lệ (tiền mặt + chuyển khoản), bỏ bill hủy.
- C: doanh thu bill thanh toán chuyển khoản.
- D/E: phiếu chi/thu hợp lệ có tính vào dòng tiền; phiếu thu chuyển nội bộ giữa các ca không tính vào E.
- F: chênh lệch thực đếm cuối ngày so với tiền dự kiến (đầu ca + doanh thu tiền mặt + thu, bao gồm nhận nội bộ − chi). Số âm là thiếu tiền. Không trừ khoản chuyển đi lần nữa vì hệ thống giữ nguyên số thực đếm ca nguồn.
- Bill/phiếu admin hoặc dữ liệu cũ chưa gắn ca tính theo ngày lịch phát sinh (`created_at` của bill, `happened_at` của phiếu). Các khoản tiền mặt này được tính vào số dự kiến khi đối chiếu F, tránh tính trùng doanh thu và tiền dư. Trang hiển thị số giao dịch chưa gắn ca để admin kiểm tra, đặc biệt quanh 0h. Ngày chỉ có giao dịch chưa gắn ca và chưa có ca chốt sẽ chờ chốt ngày.
- Ca takeaway có vòng kinh doanh dùng ngày bắt đầu vòng, kể cả qua 0h hoặc sang tháng mới. Ca cũ dùng ngày mở ca. Chỉ ghi khi cả ngày không còn ca mở và vòng đã chốt; luồng ba ca cũ chờ Ca 3, luồng ca đơn chờ ca đơn đóng.
- Chỉ B:F được ghi. Không tự tạo dòng ngày, không ghi cột A/G hay phần tổng hợp. Ngày thiếu/trùng hoặc tiêu đề không đúng sẽ báo lỗi.
- Đóng ca chỉ xếp lịch đồng bộ sau khi đã commit; Google chậm/lỗi không làm hỏng việc đóng ca. Worker tự thử lại, đồng thời phát hiện số liệu được sửa sau khi chốt. Các lần chạy được khóa để tránh ghi đè ngược thứ tự.
- Khi tắt đồng bộ, worker và nút đồng bộ không ghi dữ liệu. Dữ liệu đã ghi vẫn ở Sheet. Khi đổi link/tab, đích cũ giữ nguyên dữ liệu và đích mới được đồng bộ lại.
- Worker chỉ gọi Google cho ngày có số liệu thay đổi, lỗi hoặc chưa ghi. Chỉnh tay các ô B:F có thể bị ghi đè khi số liệu thay đổi hoặc admin đồng bộ tháng; công thức G và các cột khác được giữ nguyên.
- Nếu sửa ca/giao dịch sang ngày khác làm ngày cũ không còn nguồn dữ liệu, worker ghi 0 vào B:F của ngày cũ đã từng đồng bộ, kể cả chuyển qua tháng khác. Không xóa những ngày ứng dụng chưa từng ghi.
- Nếu ngày cũ đã từng đồng bộ vẫn còn giao dịch chưa gắn ca nhưng toàn bộ ca đã chuyển đi, giữ doanh thu/thu/chi còn lại và đối chiếu với tiền thực đếm còn lại là 0; cảnh báo hiển thị trên trang. Ngày mới chưa từng đồng bộ chỉ có giao dịch chưa gắn ca vẫn chờ chốt.
- Có thể tắt một liên kết đã lưu ngay cả khi Google đang lỗi. Worker dùng khóa MySQL; SQLite chỉ dùng trong kiểm thử.

## Kiểm tra sau triển khai

Chạy worker thủ công, kiểm tra log và trạng thái theo ngày trên trang cấu hình. Thử một ngày đã chốt, đối chiếu B:F với tổng bill, phiếu thu/chi và chênh lệch cuối ca. Nếu báo lỗi quyền Google, kiểm tra email được chia sẻ, Sheets API và biến môi trường trong cả PHP web lẫn cron.
