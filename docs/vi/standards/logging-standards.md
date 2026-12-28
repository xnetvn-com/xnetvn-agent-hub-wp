# Tiêu Chuẩn Ghi Nhật Ký & Kiểm Toán (Logging Standards)

> **Quy chuẩn ghi nhật ký kiểm toán, quản lý thông tin nhạy cảm và bảo vệ quyền riêng tư dữ liệu trong xNetVN Agent Hub WP.**

---

## 1. Nguyên Tắc An Toàn Dữ Liệu Trong Nhật Ký (Zero-Leakage Policy)

- **Cấm Tuyệt Đối Ghi Secrets:**
  - Không bao giờ ghi vào log hoặc audit bảng các chuỗi token bí mật thô (`xnv_..._secret`, hoặc `xns_..._secret` của khóa website đã bỏ), chuỗi băm HMAC, khóa Pepper, mật khẩu người dùng hoặc application passwords.
- **Không Ghi Giá Trị Tham Số Yêu Cầu (No Argument Values):**
  - Nhật ký kiểm toán chỉ ghi nhận **Tên của các tham số cấp cao nhất** (Top-level argument names) trong trường `arg_keys` (ví dụ: `["post_id", "status"]`).
  - Tuyệt đối không ghi giá trị tham số (ví dụ: nội dung bài viết, email, tiêu đề bài viết) để phòng tránh rò rỉ dữ liệu cá nhân (PII) hoặc dữ liệu nhạy cảm của khách hàng.
- **Che Dấu Địa Chỉ IP (IP Masking):**
  - Để tuân thủ GDPR, hệ thống hỗ trợ cơ chế che dấu địa chỉ IP người dùng:
    - IPv4: Xóa byte cuối (ví dụ: `192.168.1.123` -> `192.168.1.0`).
    - IPv6: Xóa 80 bit cuối (ví dụ: `2001:db8:abcd:0012::1` -> `2001:db8:abcd::`).

---

## 2. Cấu Trúc Bản Ghi Kiểm Toán (`wp_xnetvn_agent_hub_wp_audit`)

Mỗi bản ghi kiểm toán được tạo ra phải chứa đầy đủ các trường thông tin có cấu trúc chuẩn sau:

| Tên Trường | Kiểu Dữ Liệu | Mô Tả Ý Nghĩa |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | Khóa chính tự tăng của bản ghi. |
| `occurred_at` | `DATETIME` | Thời điểm sự kiện theo UTC; có chỉ mục cho lưu trữ và truy vấn. |
| `request_id` | `CHAR(16)` | Định danh yêu cầu có giới hạn để tương quan. |
| `key_id` | `CHAR(12)` | Định danh công khai của khóa, hoặc `null` khi xác thực thất bại trước khi phân tích. |
| `user_id` | `BIGINT UNSIGNED` | ID người dùng WordPress, hoặc `null` khi chưa xác định được chủ khóa. |
| `transport` | `VARCHAR(8)` | Nhãn transport ghi cho yêu cầu. |
| `protocol_version` | `VARCHAR(16)` | Phiên bản giao thức MCP khi có. |
| `mcp_method` | `VARCHAR(40)` | Phương thức MCP như `tools/call`. |
| `ability` | `VARCHAR(191)` | Tên ability chuẩn của lời gọi công cụ. |
| `outcome` | `VARCHAR(16)` | `success`, `error`, `denied`, `invalid_input`, `auth_failed` hoặc `rate_limited`. |
| `error_code` | `VARCHAR(64)` | Mã lỗi an toàn, không bao giờ là exception thô. |
| `duration_ms` | `INT UNSIGNED` | Thời gian thực thi tính bằng mili-giây khi được đo. |
| `ip` | `VARCHAR(45)` | IP peer, được che khi bật cấu hình quyền riêng tư. |
| `ua_short` | `VARCHAR(120)` | Chuỗi User-Agent đã cắt gọn. |
| `arg_keys` | `TEXT` | Danh sách JSON chỉ gồm tên tham số cấp cao nhất. |

---

## 3. Cơ Chế Ghi Bất Đồng Bộ (Buffered Asynchronous Writes)

- Để không làm suy giảm thời gian phản hồi (latency) của AI Agent, các sự kiện kiểm toán được lưu tạm thời trong bộ nhớ đệm nội bộ của tiến trình PHP (`RequestScope`).
- Yêu cầu HTTP thực thi một thao tác ghi hàng loạt (`INSERT`) vào bảng cơ sở dữ liệu tại sự kiện kết thúc vòng đời của WordPress (`shutdown` hook). Phiên STDIO đệm tối đa 1.000 sự kiện kiểm toán và ghi một lô đầy đủ tối đa 1.000 dòng trước khi xử lý thông điệp STDIO kế tiếp hoặc trước khi thêm vượt quá sức chứa. Tại shutdown, một `INSERT` hàng loạt ghi bộ đệm còn lại không rỗng, kể cả lô đầy đủ 1.000 sự kiện khi không có thông điệp nào sau đó; bộ đệm rỗng không thực thi `INSERT`. Khi lưu trữ khỏe mạnh, sự kiện STDIO không bị bỏ vì bộ đệm đạt sức chứa, và cách xử lý khi ghi thất bại giữ nguyên.
- Nếu ghi thất bại, plugin kích hoạt action `xnetvn_agent_hub_wp_audit_unavailable` và bỏ bản ghi. Plugin không ghi vào `error_log` của PHP và không làm hỏng phản hồi cho client.

---

## 4. Chính Sách Lưu Trữ & Hủy Bỏ (Retention Policy)

- Mặc định, nhật ký kiểm toán được lưu trữ trong vòng **90 ngày**.
- Một cron job định kỳ hàng ngày (`xnetvn_agent_hub_wp_purge_audit`) sẽ xóa các bản ghi cũ hơn số ngày quy định theo từng lô nhỏ (bounded batches, tối đa 1.000 bản ghi/lô) để tránh khóa bảng cơ sở dữ liệu lâu.
