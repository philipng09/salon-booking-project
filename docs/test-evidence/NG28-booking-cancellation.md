
# NG28 - Booking Cancellation & Payment Handling

## 1. Thông tin nhiệm vụ

- Dự án: SalonBook
- Người phụ trách: Ngân
- Branch: feature/ng28-booking-cancellation
- Ngày kiểm thử: 10/12/2026
- Trạng thái: Hoàn thành phạm vi hủy lịch chưa thanh toán.

## 2. Mục tiêu

- Cho phép khách hàng hủy lịch chưa thanh toán.
- Đồng bộ trạng thái Booking và Payment.
- Giải phóng khung giờ sau khi hủy.
- Hoàn lại lượt sử dụng voucher đúng một lần.
- Bảo vệ giao dịch VNPAY đang xử lý hoặc đã thanh toán.
- Đồng bộ điều kiện hiển thị nút hủy giữa frontend và backend.

## 3. Các file thay đổi

- backend/app/Http/Controllers/BookingController.php
- js/profile.js
- backend/tests/Feature/BookingCancellationTest.php
- docs/test-evidence/NG28-booking-cancellation.md

Không thay đổi database schema, migration hoặc ERD.

## 4. Quy tắc nghiệp vụ

| Trường hợp | Xử lý |
|---|---|
| Booking chưa có Payment | Cho phép hủy |
| Cash pending | Hủy Booking và Payment |
| VNPAY failed | Cho phép hủy, giữ lịch sử Payment |
| VNPAY cancelled | Cho phép hủy |
| VNPAY expired | Cho phép hủy |
| VNPAY pending | Chặn hủy, cần đối soát |
| VNPAY paid | Chặn tự hủy, liên hệ hỗ trợ |
| Booking completed | Không cho hủy |
| Booking cancelled | Không cho hủy lại |
| Còn dưới 2 giờ đến lịch hẹn | Không cho tự hủy |
| Payment không xác định | Không cho hủy |

## 5. Tính toàn vẹn dữ liệu

- Kiểm tra quyền sở hữu Booking.
- Sử dụng database transaction.
- Khóa Booking trước Payment.
- Kiểm tra toàn bộ Payment trước khi cập nhật.
- Không hủy giao dịch đã ghi nhận thanh toán.
- Hoàn voucher đúng một lần.
- Xóa expires_at của Booking đã hủy.
- Không tự khôi phục Booking đã hủy khi VNPAY báo thanh toán đến trễ.
- Giữ nguyên cơ chế xác thực chữ ký VNPAY.

## 6. Automated Tests

Lệnh kiểm thử:

    php artisan test --filter=BookingCancellationTest

Kết quả:

- Passed: 17
- Failed: 0
- Assertions: 91
- Duration: 5.66s

Database: SQLite in-memory.

## 7. Regression Tests

Lệnh kiểm thử:

    php artisan test

Kết quả ngày 10/12/2026:

- Passed: 93
- Failed: 0
- Skipped: 32
- Assertions: 484
- Duration: 18.94s

32 test MySQL NG13 được skip theo cơ chế opt-in.
Bộ MySQL NG13 đã vượt qua lần kiểm thử riêng trước NG28,
nhưng chưa chạy lại sau NG28.

## 8. Kiểm thử thực tế trên localhost

Database: MySQL - salonbook_db.

### 8.1. Hủy lịch tiền mặt

- Booking ID: 28
- Payment ID: 11
- Salon: New Hair Salon
- Stylist ID: 18
- Ngày hẹn: 14/12/2026
- Khung giờ: 14:00 - 14:45
- Tổng tiền: 150000 VND
- Booking status: cancelled
- Payment method: cash
- Payment status: cancelled
- Booking expires_at: null
- Payment expires_at: null
- Payment paid_at: null

Kết quả: PASS.

### 8.2. Giải phóng khung giờ

Khách hàng có thể chọn lại khung giờ đã hủy.

Kết quả: PASS.

### 8.3. Hoàn voucher

Voucher: SALONBOOK10.

- Trước khi đặt: used_count = 4
- Sau khi đặt: used_count = 5
- Sau khi hủy: used_count = 4

Kết quả: PASS.

## 9. Giới hạn và hướng phát triển

- QueryDR thực tế trên VNPAY Sandbox trả về HTTP 200,
  response code 99 - Unexpected error.
- Phản hồi không chứa chữ ký xác thực.
- Không bỏ qua cơ chế kiểm tra chữ ký.
- Chưa bật đối soát VNPAY tự động trên môi trường thực tế.
- Chưa triển khai Refund API.
- Chưa triển khai quy trình yêu cầu và xét duyệt hoàn tiền.
- Không triển khai hoàn tiền mặt đã thu.
- Các giao dịch đã thanh toán vẫn được bảo vệ.
- Hoàn tiền VNPAY được đưa vào hướng phát triển tiếp theo.

## 10. Deployment

- Localhost: PASS trong phạm vi đã kiểm thử.
- Tenten: Chưa triển khai NG28 tại thời điểm lập tài liệu.
- Không yêu cầu migration mới cho NG28.
- Không yêu cầu chạy lại seeder.
- Giữ nguyên cấu hình Merchant VNPAY của từng môi trường.
