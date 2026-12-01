# Đồng bộ Sheet và công bố phiếu lương

## Cấu hình máy chủ

1. Bật Google Sheets API trong Google Cloud, tạo service account và tải khóa JSON.
2. Lưu khóa ngoài thư mục public và ngoài Git. Đặt biến môi trường `PAYROLL_GOOGLE_CREDENTIALS` thành đường dẫn tuyệt đối tới tệp. PHP cần cURL và OpenSSL.
3. Chia sẻ từng file Google Sheet cho email service account với quyền Editor. Email hiển thị trong phần cấu hình đợt lương; khóa bí mật không gửi ra trình duyệt.

Tài liệu Google: https://developers.google.com/identity/protocols/oauth2/service-account và https://developers.google.com/workspace/sheets/api/reference/rest/v4/spreadsheets.values/batchUpdate

## Mỗi đợt lương

Mở Chi tiết bảng lương → Đồng bộ Sheet & công bố phiếu lương. Nhập link, tên tab, tiền tố quầy và chữ cái cột. Ví dụ thêm cột mã đồng bộ `CF-001`; mã chấm công trên web vẫn là `001`. Giữ định dạng cột mã là văn bản. Ba quầy có thể cùng trỏ một file/tab với tiền tố khác nhau.

Lưu → Kiểm tra kết nối → Xem trước → Đồng bộ giờ & đối soát. Chỉ ghi hai cột giờ cho dòng đã khớp. Không cộng dồn. Sheet phải tính toán đồng bộ, không dùng hàm nhập dữ liệu bất đồng bộ cho kết quả lương. Đối soát đọc số nguyên gốc, so chính xác tới 0,01 đồng với tiền lương đã lưu trên web. Web hiện làm tròn lên nghìn; công thức Sheet phải cùng quy tắc.

Dòng mới: chọn người, dòng mẫu đúng nhóm, dòng đích trống trong tab rồi xác nhận. Chỉ sao chép công thức, không sao chép giá trị riêng của người mẫu. Công thức tham chiếu tương đối sẽ dịch sang dòng mới; công thức chứa đơn giá cố định vẫn cần quản lý kiểm tra. Thực nhận mới được đặt bằng Tổng tiền để không kế thừa tiền ứng. Kiểm tra rồi đồng bộ lại. Không thay đổi cấu trúc dòng hoặc sắp xếp Sheet trong khi đang đồng bộ.

Lương tháng/fixed và loại lương không rõ không tham gia. Dòng thiếu mã, trùng mã, thiếu số tiền hoặc lỗi công thức không được xem là 0. Dữ liệu ngoài vùng A1:ZZ5000 không được đồng bộ.

## Ký nhận

Trong cấu hình Sheet, nhập cột **Ký nhận** (ví dụ `I` theo bảng lương) rồi lưu. Cấu hình đợt lương cũ cần bổ sung cột này trước khi sử dụng. Để trống nếu chưa dùng ký nhận.

Checkbox **Ký nhận** có trên bảng nhân viên, thẻ nhân viên trên điện thoại và cạnh nút **Sao chép ảnh lương**. Tích để ghi `x`, bỏ tích để xóa `x` trên đúng dòng nhân viên theo giờ. Trạng thái được đọc từ Sheet khi mở đợt lương; dùng **Tải lại ký nhận** nếu có người sửa Sheet trực tiếp. Dòng thiếu/trùng mã và ô chứa nội dung khác hoặc công thức sẽ bị khóa để tránh ghi đè. Nếu thao tác gặp lỗi, tải lại trạng thái trước khi thử tiếp.

Kiểm thử: `php scripts/payroll-receipt-test.php` và `node scripts/payroll-receipt-browser.test.mjs`.

## Công bố

Nếu đã nối Sheet, phải đối soát mọi dòng theo giờ khớp trước khi công bố. Công bố kiểm tra lại Sheet và lấy `Tổng tiền - Thực nhận còn lại` làm tiền ứng (giả định chỉ trừ ứng). Nếu chưa nối Sheet, có thể công bố lương web, nhưng ứng/thực nhận sẽ hiển thị chưa đối soát.

Trang `/tra-cuu-luong`: chọn quầy → kỳ đã công bố → mã chấm công → nhập lại mã. Không có mật khẩu theo yêu cầu; bất kỳ ai biết thông tin này cũng xem được phiếu. API chỉ trả một phiếu đã công bố, không danh sách nhân viên. Giới hạn 30 lần tra cứu/IP/phút. Không dùng dữ liệu nháp. Thu hồi công bố sẽ dừng tra cứu; công bố lại thay thế ảnh chụp dữ liệu cũ. Thay đổi loại lương ở kỳ khác không đổi ảnh chụp kỳ đã công bố.

Các bảng `payroll_publications`, `payroll_lookup_limits` được tạo tự động như cơ chế schema hiện có của dự án. Không có tác vụ tự công bố. Thao tác đồng bộ và công bố cần quyền `payroll.access` và quyền quầy.

## Kiểm tra

`php scripts/payroll-publication-test.php`

`npm run build`

Cần kiểm tra tích hợp với một Sheet thử có công thức và MySQL thực tế trước khi áp dụng bảng lương thật. Không lưu khóa dịch vụ vào repository.
