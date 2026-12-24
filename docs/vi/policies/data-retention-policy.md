# Chính Sách Lưu Trữ & Hủy Bỏ Dữ Liệu (Data Retention Policy)

> **Quy định về thời hạn lưu trữ, chu kỳ dọn dẹp tự động và phương thức hủy bỏ an toàn dữ liệu kiểm toán và khóa API trong xNetVN Agent Hub WP.**

---

## 1. Mục Đích & Nguyên Tắc

- Đảm bảo hệ thống duy trì đầy đủ bằng chứng kiểm toán phục vụ công tác điều tra an toàn thông tin và giám sát tuân thủ.
- Đồng thời tuân thủ nguyên tắc giới hạn thời gian lưu trữ dữ liệu cá nhân theo Quy định chung về bảo vệ dữ liệu (GDPR Điều 5.1(e)).
- Ngăn ngừa tình trạng phình to cơ sở dữ liệu làm suy giảm hiệu năng website theo thời gian.

---

## 2. Thời Hạn Lưu Trữ Quy Định (Retention Schedule)

| Loại Dữ Liệu | Nơi Lưu Trữ | Thời Hạn Lưu Trữ Mặc Định | Cơ Chế Hủy Bỏ |
|---|---|---|---|
| **Khóa API Đang Hoạt Động** | `*_xnetvn_agent_hub_wp_keys` | Tối đa 365 ngày (hoặc theo ngày hết hạn `expires_at` do người dùng đặt) | Tự động hết hiệu lực khi đến ngày; thu hồi lập tức khi người dùng yêu cầu |
| **Khóa API Đã Thu Hồi / Hết Hạn** | `*_xnetvn_agent_hub_wp_keys` | Giữ lại sau khi thu hồi/hết hạn | Chưa có cơ chế tự động dọn bảng khóa; bản ghi còn đến khi xóa dữ liệu cá nhân hoặc gỡ plugin |
| **Khóa máy theo website** | `*_xnetvn_agent_hub_wp_site_keys` | Giữ lại sau khi hết hạn; thu hồi ngay khi có yêu cầu | Hết hiệu lực sau khi hết hạn; ghi nhận thu hồi trong `revoked_at`; chưa có cơ chế tự động dọn bảng khóa |
| **Nhật Ký Kiểm Toán (Audit Logs)** | `*_xnetvn_agent_hub_wp_audit` | **90 ngày** mặc định (validator chấp nhận 1 đến 4.194.304 ngày trong Cài đặt) | Tự động xóa theo lô nhỏ qua Cron hàng ngày |
| **Bộ Đếm Giới Hạn Tần Suất** | `wp_options` / Redis Cache | 60 giây (theo cửa sổ trượt) | Hết hạn theo TTL, và được dọn bởi cron kiểm toán hàng ngày khi cũ hơn 3 phút |
| **Dữ Liệu Cá Nhân Của Người Dùng Đã Bị Xóa** | `*_xnetvn_agent_hub_wp_keys`, `*_xnetvn_agent_hub_wp_site_keys` & `*_xnetvn_agent_hub_wp_audit` | Ngay khi có yêu cầu xóa | Khóa cá nhân bị xóa; bản ghi audit và tham chiếu `created_by`/`revoked_by` trên khóa site được ẩn danh qua quy trình WordPress Erase Personal Data |

---

## 3. Quy Trình Dọn Dẹp Định Kỳ (Automated Purge Workflow)

1. **Lập lịch Cron Job:**  
   Hệ thống đăng ký sự kiện cron hàng ngày `xnetvn_agent_hub_wp_purge_audit`.
2. **Xóa theo lô có giới hạn (Bounded Batches):**  
   - Tiến trình thực hiện xóa tối đa **1.000 bản ghi** trong một câu lệnh `DELETE ... WHERE occurred_at < ... LIMIT 1000`.
   - Nếu số lượng bản ghi cần xóa lớn hơn 1.000, hệ thống sẽ tự động lập lịch tiếp theo để xử lý phần tồn đọng nhằm không gây khóa bảng cơ sở dữ liệu dài hoặc làm chậm các truy vấn của người dùng website.
3. **Tín hiệu khi thất bại:**
   Lần dọn thất bại kích hoạt action `xnetvn_agent_hub_wp_audit_unavailable`. Không có số lượng thành công nào được ghi vào log.

---

## 4. Xử Lý Khi Gỡ Bỏ Hoàn Toàn Plugin (Uninstallation)

- Khi plugin bị gỡ bỏ thông qua menu Quản trị Plugins hoặc lệnh `wp plugin delete`:
  - **Mặc định:** Quy trình `uninstall.php` sẽ xóa bỏ hoàn toàn tất cả các bảng cơ sở dữ liệu (`wp_xnetvn_agent_hub_wp_keys`, `wp_xnetvn_agent_hub_wp_site_keys`, `wp_xnetvn_agent_hub_wp_audit`), khóa Pepper và toàn bộ các options liên quan.
  - **Bảo lưu dữ liệu:** Nếu Quản trị viên đã tắt tùy chọn `delete_data_on_uninstall` (mặc định bật) trong trang Cài đặt, toàn bộ dữ liệu bảng sẽ được giữ nguyên vẹn để phục vụ việc kích hoạt lại sau này.
  - **Lựa chọn không đọc được:** Nếu không đọc được lựa chọn `delete_data_on_uninstall` đã lưu, dữ liệu cũng được giữ lại. Lựa chọn đọc được vẫn được làm theo, kể cả khi một cài đặt khác đã lưu không hợp lệ. Trên mạng nhiều trang, một trang giữ dữ liệu thì tùy chọn thông báo của mọi người dùng cũng được giữ lại.
