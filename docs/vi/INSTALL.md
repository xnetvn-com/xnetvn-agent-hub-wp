# Hướng Dẫn Cài Đặt & Cấu Hình Hệ Thống

> **Tài liệu cài đặt chính thức cho xNetVN Agent Hub WP (`xnetvn-agent-hub-wp`).**

---

## 1. Yêu Cầu Tiên Quyết (Prerequisites)

### 1.1 Yêu Cầu Phần Mềm
- **PHP:** Phiên bản tối thiểu **PHP 8.2** (Khuyến nghị PHP 8.3 trở lên).
  - Yêu cầu các extension PHP bắt buộc: `mysqli`, `json`, `hash`, `pcre`, `openssl`, `mbstring`.
  - Bộ kiểm tra môi trường chạy ban đầu (`Bootstrap`) hỗ trợ từ cú pháp PHP 7.2 trở lên để đưa ra thông báo lỗi rõ ràng nếu môi trường hosting chưa đạt PHP 8.2.
- **WordPress:** Phiên bản tối thiểu **WordPress 6.9** (Tương thích và đã kiểm thử trên WordPress 7.2).
- **Cơ Sở Dữ Liệu:**
  - MySQL 8.0 trở lên hoặc MariaDB 10.6 trở lên.
  - Bộ máy lưu trữ **InnoDB** là bắt buộc để hỗ trợ giao dịch khóa mức hàng nguyên tử (Atomic row-level locking cho tác vụ xoay vòng khóa API).
- **Web Server:**
  - Nginx, Apache hoặc LiteSpeed với hỗ trợ **HTTPS/TLS**.
  - MCP yêu cầu kết nối an toàn HTTPS (ngoại trừ môi trường dev khi định nghĩa hằng số kiểm thử).
- **Plugin phụ thuộc:**
  - Plugin **`mcp-adapter`** (WordPress Official MCP Adapter) là bắt buộc để dùng MCP. Có thể kích hoạt xNetVN Agent Hub trước; plugin hiển thị thông báo quản trị và giữ MCP tắt cho tới khi adapter tương thích được kích hoạt.

---

## 2. Các Phương Thức Cài Đặt

### Phương thức 1: Cài đặt từ Tệp Gói Phát Hành (.zip)

1. Tải tệp bản phát hành `xnetvn-agent-hub-wp-1.0.0.zip` từ trang Releases chính thức.
2. Đăng nhập vào trang quản trị WordPress (`wp-admin`).
3. Truy cập **Plugins → Add Plugin → Upload Plugin**.
4. Chọn tệp `.zip` vừa tải về và nhấn **Install Now**.
5. Nhấn **Activate Plugin**.

### Phương thức 2: Cài đặt qua Git & Composer (Dành cho Lập trình viên)

1. Truy cập thư mục plugins trên máy chủ hoặc môi trường phát triển:
   ```bash
   cd /path/to/wordpress/wp-content/plugins/
   ```
2. Clone kho lưu trữ dự án:
   ```bash
   git clone https://github.com/xnetvn-com/xnetvn-agent-hub-wp.git xnetvn-agent-hub-wp
   cd xnetvn-agent-hub-wp
   ```
3. Cài đặt các gói phụ thuộc runtime qua Composer:
   ```bash
   composer install --no-dev --optimize-autoloader
   ```
4. Kích hoạt plugin qua WP-CLI:
   ```bash
   wp plugin activate xnetvn-agent-hub-wp
   ```

### Phương thức 3: Triển khai với Docker / WP-Env

Dự án hỗ trợ môi trường kiểm thử cô lập thông qua `docker compose` và `@wordpress/env`:
```bash
# Khởi động môi trường kiểm thử
npm run env:start

# Hoặc dùng script của Remote Test Lab
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" up
```

---

## 3. Quá Trình Khởi Tạo & Migration Cơ Sở Dữ Liệu

Khi plugin được kích hoạt, thành phần `MigrationProvider` sẽ tự động kiểm tra phiên bản schema và khởi tạo 2 bảng dữ liệu riêng biệt:
1. `wp_xnetvn_agent_hub_wp_keys`: Quản lý khóa API cá nhân, băm HMAC, thời hạn và phạm vi quyền.
2. `wp_xnetvn_agent_hub_wp_audit`: Lưu trữ nhật ký kiểm toán yêu cầu MCP.

Plugin chỉ tạo khóa bí mật Pepper (32 bytes ngẫu nhiên) ở lần đầu tạo, xoay hoặc xác minh khóa và lưu tại option `xnetvn_agent_hub_wp_pepper` với cấu hình không autoload (`autoload = 'no'`).

Nếu triển khai trên WordPress Multisite, schema sẽ tự động được tạo riêng biệt cho từng site khi site đó kích hoạt plugin hoặc khi có yêu cầu đầu tiên đến site đó.

---

## 4. Cấu Hình Sau Cài Đặt

1. **Kiểm tra HTTPS:** Đảm bảo chứng chỉ SSL/TLS hoạt động bình thường trên tên miền website.
2. **Cấu hình Reverse Proxy / Load Balancer (Nếu có):**
   - Nếu website nằm sau Cloudflare, AWS ALB hoặc Nginx Reverse Proxy, hãy cấu hình các dải IP proxy tin cậy (`trusted_proxy_cidrs`) và bật `X-Forwarded-Proto` trong `trusted_proxy_headers` tại menu **Agent Hub → Cài đặt** để plugin xác nhận HTTPS. Plugin không lấy IP client từ header chuyển tiếp; nó dùng địa chỉ peer của socket.
3. **Cấu hình Nguồn Gốc (Origin):**
   - Mặc định, plugin cho phép các client phi trình duyệt (không gửi header `Origin`).
   - Nếu kết nối qua Web Browser hoặc Web-based AI Tools, hãy thêm URL nguồn gốc vào danh sách tin cậy tại cài đặt.
4. **Bật máy chủ:** bản cài mới có máy chủ MCP ở trạng thái tắt. Hãy bật **Enable the MCP server** tại menu **Agent Hub → Cài đặt**.
5. **Tạo khóa:** đăng nhập bằng một tài khoản không phải quản trị viên, ví dụ một Editor, rồi tạo khóa trên trang **Hồ sơ (Profile)** của tài khoản đó. Quản trị viên không thể giữ khóa.

---

## 5. Gỡ Bỏ Plugin (Uninstallation)

Khi xóa plugin qua giao diện WordPress hoặc lệnh `wp plugin delete`:
- Mặc định, quy trình `uninstall.php` sẽ xóa toàn bộ các bảng cơ sở dữ liệu `*_xnetvn_agent_hub_wp_keys` và `*_xnetvn_agent_hub_wp_audit`, khóa Pepper và các options liên quan.
- Nếu muốn giữ lại dữ liệu khi gỡ bỏ (để nâng cấp hoặc cài đặt lại sau này), hãy tắt tùy chọn **"Xóa dữ liệu plugin khi gỡ bỏ" (Delete plugin data when uninstalled)** trong phần Cài đặt trước khi tiến hành xóa plugin. Tùy chọn này mặc định bật.
- Plugin giữ nguyên dòng cài đặt đã lưu mà nó không đọc được. Quy trình gỡ bỏ giữ lại dữ liệu khi không đọc được lựa chọn gỡ bỏ đã lưu; lựa chọn đọc được vẫn được làm theo, kể cả khi một cài đặt khác đã lưu không hợp lệ. Quy trình gỡ bỏ cũng giữ lại dữ liệu khi không thể xác nhận rằng không có cài đặt nào được lưu. Hãy sửa phần cài đặt đã lưu trước nếu bạn muốn xóa dữ liệu.
