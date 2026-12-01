# Xem tồn kho theo ngày và chốt kiểm kho muộn

Áp dụng cho **Tồn kho → Kho nguyên liệu** và phiếu **Kiểm kho** của kho chính. Kho hàng liên kết POS, tồn nguyên liệu tại quầy và bán thành phẩm dùng các luồng riêng.

## Xem tồn

Chọn **Ngày xem tồn** để xem số tồn cuối ngày đó, cùng nhập/xuất trong ngày. Mặc định là hôm nay theo giờ Việt Nam. Excel xuất cùng ngày đang chọn; giá trị tồn vẫn tính bằng giá vốn hiện tại, không phải giá vốn lịch sử. Khi xem ngày cũ, thao tác sửa tồn trực tiếp bị ẩn.

Số tồn được dựng từ phiếu nhập đã hạch toán (đơn vị cơ sở đã lưu), phiếu xuất đã trừ kho, điều chỉnh và mốc kiểm kho hoàn tất. Phiếu nháp, phiếu xuất hủy và dòng chưa trừ kho không tính vào tồn. Dữ liệu cũ thiếu lịch sử hoặc từng sửa tồn ngoài các phiếu có thể không phản ánh đầy đủ số tồn thực tế trong quá khứ; đây không phải bản sao dữ liệu bất biến của từng ngày.

## Chốt kiểm kho

**Ngày kiểm** là ngày có hiệu lực của mốc chốt cuối ngày. **Ngày giờ tạo** và **Chốt lúc** tiếp tục lưu thời gian thao tác thực tế. Đổi ngày kiểm sẽ đối chiếu lại tồn máy theo ngày mới; số thực đếm được giữ nguyên.

Ví dụ: ngày 30/11 đếm còn 10, ngày 01/12 xuất 2, đến 02/12 mới xác nhận phiếu 30/11. Mốc 30/11 vẫn là 10 và tồn sau khi xuất là 8. Nếu đã có kiểm kho ngày mới hơn, chốt phiếu cũ chỉ bổ sung mốc cũ, không ghi đè số tồn của mốc mới.

Bổ sung các phiếu nhập/xuất còn thiếu **khi kiểm kho đang là bản nháp**, rồi bấm **Đối chiếu tồn máy theo ngày kiểm** trước khi chốt. Sau khi chốt, hệ thống không cho hoàn thành hay thay đổi nhập/xuất có ngày nằm trong hoặc trước mốc đã chốt của mặt hàng đó. Điều chỉnh mới cần ghi ở ngày đang mở. Thay đổi giá hoặc ghi chú không làm đổi số lượng vẫn giữ luồng hiện có.

Các mốc cùng ngày theo thứ tự xác nhận; nếu xác nhận trong cùng một giây thì dùng thứ tự dòng lưu trong cơ sở dữ liệu. Lịch sử kho hiển thị ngày có hiệu lực của kiểm kho, đồng thời giữ thời gian xác nhận thực tế.

## Kiểm thử

```text
php scripts/inventory-as-of-test.php
php scripts/inventory-as-of-db-test.php
node scripts/inventory-as-of-browser.test.mjs
php scripts/inventory-check-validation-test.php
php scripts/inventory-check-permissions-test.php
php scripts/inventory-stock-adjustment-test.php
php scripts/inventory-receipt-completion-test.php
php scripts/inventory-receipt-reversal-test.php
php scripts/inventory-issue-corrections-test.php
php scripts/inventory-issues-endpoint-test.php
npm run build
```

Kiểm thử tích hợp dữ liệu dùng SQLite cô lập, chưa thay thế đối soát với MySQL và dữ liệu kho thật trước khi triển khai.
