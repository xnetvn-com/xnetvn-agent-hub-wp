# Hướng Dẫn Cấu Hình Môi Trường (Environment Configuration)

> **Tài liệu chi tiết về các biến môi trường, hằng số cấu hình và cài đặt tùy chọn của xNetVN Agent Hub WP.**

---

## 1. Các Hằng Số PHP / WordPress Cấu Hình (Constants)

Các hằng số sau có thể được định nghĩa trong tệp `wp-config.php` để tùy chỉnh hành vi của plugin:

| Hằng số | Kiểu | Mặc định | Hành vi |
|---|---|---|---|
| `XNETVN_AGENT_HUB_WP_ALLOW_INSECURE` | `bool` | `false` | Chỉ cho HTTP khi môi trường là local/development; không bật trên production. |


---

## 2. Các Tùy Chọn Cơ Sở Dữ Liệu (WordPress Options)

Các cài đặt này được lưu trữ trong bảng `wp_options` của từng website (hoặc từng site con trong mạng Multisite):

### 2.1 Cấu Hình Hệ Thống (`xnetvn_agent_hub_wp_settings`)
Lưu dưới dạng mảng JSON hoặc serialize với các trường khóa:

| Cài đặt | Kiểu | Mặc định |
|---|---|---|
| `enabled` | `bool` | `false` |
| `allowed_roles_override` | `null or array` | `null` |
| `tier_ceiling` | `string` | `"write"` |
| `max_keys_per_user` | `int` | `10` |
| `max_key_lifetime_days` | `int` | `365` |
| `allowed_origins` | `array` | `[]` |
| `site_ip_allowlist` | `array` | `[]` |
| `trusted_proxy_headers` | `array` | `[]` |
| `trusted_proxy_cidrs` | `array` | `[]` |
| `fallback_header_enabled` | `bool` | `true` |
| `rate_limit_key_per_min` | `int` | `120` |
| `rate_limit_auth_fail_per_min_ip` | `int` | `10` |
| `output_max_bytes` | `int` | `262144` |
| `audit_retention_days` | `int` | `90` |
| `anonymize_ip` | `bool` | `false` |
| `disable_adapter_default_server` | `bool` | `false` |
| `notify_key_created` | `bool` | `true` |
| `notify_key_revoked` | `bool` | `true` |
| `notify_key_expiring` | `bool` | `true` |
| `notify_unusual_ip` | `bool` | `true` |
| `delete_data_on_uninstall` | `bool` | `true` |
| `media_data_max_bytes` | `int` | `1048576` |
| `media_pixels_max` | `int` | `40000000` |
| `media_mime_denylist` | `array` | `[]` |

Option WordPress không autoload lưu mảng PHP. Các mặc định trên lấy từ WpSiteSettings::DEFAULTS. Bản cài mới có máy chủ tắt cùng trần `write`; option được lưu với các mặc định này ở lần đầu tải một trang quản trị; quản trị viên bật máy chủ và chọn trần trong Agent Hub Settings. Toolset của khóa lấy từ registry; không có option enabled_toolsets. Khoảng media: byte base64 1024..8388608; điểm ảnh 1000000..100000000. Danh sách MIME chỉ thu hẹp. Plugin không tự gửi yêu cầu HTTP nào ra ngoài. Đây là ngân sách đề xuất, không phải năng lực production đã đo.

### 2.2 Khóa Bí Mật Pepper (`xnetvn_agent_hub_wp_pepper`)
- **Giá Trị:** Chuỗi nhị phân 32 byte sinh ngẫu nhiên bằng `random_bytes(32)`.
- **Cấu hình Autoload:** `autoload = 'no'` (Bắt buộc không nạp tự động vào bộ nhớ của mọi request WordPress thông thường).
- **Mục đích:** Khóa bí mật dùng cho hàm `hash_hmac('sha256', $secret, $pepper)` khi xác thực khóa API.

---

## 3. Cấu Hình Cho Từng Môi Trường (Environment Profiles)

### 3.1 Môi Trường Phát Triển Cục Bộ (Local / Development)
- Cho phép bật `XNETVN_AGENT_HUB_WP_ALLOW_INSECURE = true` nếu thử nghiệm không có chứng chỉ SSL cục bộ.
- Bật `WP_DEBUG = true` và `WP_DEBUG_LOG = true`.
- Sử dụng công cụ WP-Env hoặc Docker Compose.

### 3.2 Môi Trường Staging & Kiểm Thử Tự Động (Staging / CI)
- Bắt buộc bật HTTPS đầy đủ.
- Cấu hình Redis Cache để kiểm thử bộ đếm tần suất phân tán.
- Chạy toàn bộ ma trận kiểm thử tích hợp và E2E.

### 3.3 Môi Trường Sản Xuất (Production)
- Bắt buộc HTTPS/TLS với chứng chỉ hợp lệ.
- Giữ trần site ở mặc định `write` đã xuất bản trừ khi quy trình đã duyệt cần xóa vĩnh viễn; chỉ nâng lên `destructive` khi thật cần.
- Cấu hình dải IP Proxy/CDN chính xác để bảo vệ chống giả mạo IP (IP Spoofing).
- Đảm bảo cơ sở dữ liệu MySQL sử dụng bộ máy InnoDB và đã cấu hình sao lưu định kỳ cho bảng `wp_xnetvn_agent_hub_wp_keys` và option Pepper.
