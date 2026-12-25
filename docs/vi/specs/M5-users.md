# M5 — Hợp đồng Users

Căn cứ thiết kế: D1 đến D4 đã chốt ngày 2026-10-09; sửa đổi ngày 2026-12-25 theo ADR-0021. Các công cụ quản trị người dùng và mức Admin đã bị gỡ vì WordPress.org từ chối plugin khi dịch vụ bên ngoài quản trị được site. Chỉ còn thao tác đọc hồ sơ của chính chủ khóa; nghiệm thu runtime đầy đủ và cổng bảo mật M5 độc lập vẫn còn mở. Bản tiếng Anh (`docs/en/specs/M5-users.md`) là nguồn chuẩn.

## Ranh giới thực thi riêng tư

Một ability dùng toolset `users`: `get-my-profile` ở tier `read` với quyền hiển thị `read`. Quyền hiển thị không thay thế quyền của core. HTTP yêu cầu AuthContext của chủ khóa đã xác minh; tier khóa/site và danh sách allow/deny vẫn giao với quyền hiện tại. Pack không bao giờ đổi actor. Các tên quản trị đã gỡ bị cấm vĩnh viễn trong `HardDeny` và không bao giờ được đăng ký; không công cụ MCP nào tạo, sửa, đổi vai trò, cấm, đặt lại hay hủy phiên tài khoản, và không cài đặt plugin, theme hay site nào đổi qua MCP.

| Ability | Tier | Backing | Ràng buộc thêm |
|---|---|---|---|
| get-my-profile | read | REST GET me edit | Chỉ chính chủ, email khi xin |

Mỗi definition có đủ bốn annotation readonly/destructive/idempotent/openWorldHint. Mọi mô tả là tiếng Anh cố định, coi giá trị hồ sơ là dữ liệu không tin cậy.

## Hợp đồng đầu vào

Mọi gốc đầu vào là object với additionalProperties=false. `get-my-profile` nhận danh sách `fields` tùy chọn trong mười lăm trường DTO được duyệt; trường lạ là lỗi `invalid_params`. Không còn đầu vào quản trị nào đã gỡ.

## Hợp đồng đầu ra

Phép chiếu mặc định trả `id`, `name`, `slug` và `roles`. Danh sách `fields` tùy chọn chọn trong `id`, `name`, `slug`, `link` (chỉ khi chuỗi), `roles`, `registered_date` UTC Z, `description`, `url`, `username`, `email`, `first_name`, `last_name`, `nickname`, `locale` và `meta`; các trường nhóm B (username, email, first_name, last_name, nickname, locale, meta) cần kiểm tra edit trên chủ sở hữu. Không bao giờ có status, protected, ban, avatar_urls, capabilities, pass, khóa kích hoạt, session, embeds hay trường plugin tiêm. Đầu ra qua OutputPipeline xóa nhạy cảm và giới hạn byte.

## Bảo vệ và thông tin xác thực

`DelegationEligibility` từ chối mọi khóa của quản trị viên, siêu quản trị viên hoặc người mang capability đặc quyền khi tạo, xoay, gia hạn hoặc dùng khóa; `xnetvn_agent_hub_wp_user_privileged_caps` là bộ lọc chỉ thêm. Không nhận hay trả mật khẩu, và không đổi email tài khoản. Các đường ghi đã gỡ không để lại mã dọn dẹp: site phát triển cũ giữ vai trò hoặc metadata tài khoản cũ tới khi có người sửa tay trong WordPress.

## Lỗi và giới hạn

Các mã đã gỡ `duplicate_user`, `protected_account`, `role_unavailable` và `cooldown_active` không còn; thao tác đọc hồ sơ dùng các mã chung (`invalid_params`, `forbidden`, `not_found`, `tool_unavailable`, `internal_error`). Không còn đường ghi người dùng, vai trò, plugin hay theme; `INV-009` từ chối mọi lệnh gọi hoặc tuyến mới thêm một đường như vậy.

Không thêm cài đặt site mới: toolset `users` tự động từ registry; không đụng `WpSiteSettings`, `ENVIRONMENT.md` hay màn hình quản trị.
