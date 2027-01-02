# Tiêu Chuẩn Thiết Kế Giao Diện Lập Trình (API Standards)

> **Quy chuẩn thiết kế giao thức MCP (Model Context Protocol) và giao diện REST API quản trị trong xNetVN Agent Hub WP.**

---

## 1. Ranh Giới Hai Giao Diện Độc Lập

Hệ thống cung cấp hai bề mặt API hoàn toàn độc lập với các mục đích và cơ chế bảo vệ khác nhau:

```
                                  HỆ THỐNG API
                                       │
            ┌──────────────────────────┴──────────────────────────┐
            ▼                                                     ▼
    [1. Tuyến Giao Thức MCP]                            [2. Tuyến Quản Trị REST]
- Tuyến: /wp-json/xnetvn-agent-hub-wp/mcp          - Tuyến: /wp-json/xnetvn-agent-hub-wp/v1/*
- Dành cho: AI Agents                              - Dành cho: Quản trị viên tại Dashboard WP
- Xác thực: Bearer Token duy nhất                  - Xác thực: Cookie WP + wp_rest Nonce
- Bỏ qua Cookie & Nonce (giảm nguy cơ CSRF)        - Từ chối Bearer Token
```

---

## 2. Tiêu Chuẩn Giao Thức MCP (MCP Specification)

### 2.1 Định Danh & Đặt Tên Công Cụ (Tool Naming)
- **Cú pháp định danh:** `xnetvn/<verb>-<noun>` (viết thường hoàn toàn, phân tách bằng dấu gạch ngang).
- **Ví dụ chuẩn:**
  - `xnetvn/get-session-info`
  - `xnetvn/get-site-info`
  - `xnetvn/discover-abilities`
  - `xnetvn/get-ability-info`
  - `xnetvn/execute-ability`
  - `xnetvn/list-posts`
  - `xnetvn/create-post`

### 2.2 Ràng Buộc JSON Schema Nghiêm Ngặt
- Mọi Ability bắt buộc phải khai báo đầy đủ **Input Schema** và **Output Schema** dưới dạng root object.
- **Input Schema:**
  - `type: "object"`
  - `additionalProperties: false` (ngăn chặn chèn các tham số lạ ngoài ý muốn).
  - Khai báo rõ kiểu dữ liệu, độ dài tối đa (`maxLength`), định dạng chuỗi regex (`pattern`) và giá trị mặc định (`default`).
- **Output Schema:**
  - Cấu trúc phản hồi phải rõ ràng, có kiểu dữ liệu tường minh.
  - Các mảng dữ liệu (collections) phải được bọc trong object có phân trang: `{ items: [...], total: int, page: int, total_pages: int }`.
  - Giá trị khai báo là `object` luôn được trả về dưới dạng JSON object, kể cả khi rỗng (`{}`). `OutputPipeline` bảo đảm điều này cho mọi pack, nên projection không cần ép kiểu.

### 2.3 Quản Lý Cấp Độ Rủi Ro (Risk Tiers)
Mọi công cụ phải thuộc đúng 1 trong 3 cấp độ:
- `read`: Chỉ đọc dữ liệu không nhạy cảm (idempotent, an toàn).
- `write`: Tạo hoặc cập nhật nội dung, hoặc chuyển nội dung vào thùng rác (có side-effect nhưng có thể khôi phục).
- `destructive`: Xóa vĩnh viễn dữ liệu (không thể hoàn tác).

---

## 3. Tiêu Chuẩn REST API Quản Trị (`/v1/*`)

### 3.1 Quy Chuẩn Endpoint
- **Phương thức HTTP (HTTP Methods):**
  - `GET`: Truy vấn dữ liệu (không có side-effects).
  - `POST`: Tạo mới tài nguyên (ví dụ: tạo khóa API).
  - `PATCH`: Cập nhật tài nguyên tại chỗ; sửa scope của khóa API chỉ được thu hẹp quyền.
  - `PUT`: Áp một hoặc nhiều trường cài đặt site; trường bị bỏ qua giữ giá trị hiện tại. Đây không phải thao tác narrow-only.
  - `DELETE`: Xóa hoặc thu hồi tài nguyên (ví dụ: thu hồi khóa API).
- **Các endpoint chính:**
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/keys`: Danh sách khóa API của người dùng hoặc toàn site.
  - `POST /wp-json/xnetvn-agent-hub-wp/v1/keys`: Tạo khóa API mới.
  - `POST /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}/rotate`: Xoay vòng khóa API nguyên tử.
  - `DELETE /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}`: Thu hồi khóa API.
  - `PATCH /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}`: Đổi tên khóa hoặc thu hẹp phạm vi của khóa.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/tools`: Liệt kê danh mục công cụ cho màn hình Tools.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/diagnostics/auth-header`: Báo cho biết header Authorization có tới được PHP hay không.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/audit`: Truy vấn nhật ký kiểm toán có phân trang.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/settings`: Lấy cấu hình toàn site.
  - `PUT /wp-json/xnetvn-agent-hub-wp/v1/settings`: Cập nhật các trường cấu hình site; yêu cầu được trộn với cấu hình hiện tại. Giá trị không hợp lệ trả `400 Bad Request` với `WP_Error` có `data.params` ánh xạ từng tên cài đặt lỗi sang thông báo tiếng Anh cố định và không bao giờ chứa giá trị đã gửi; không có gì được lưu. Sáu cài đặt dạng danh sách (`allowed_roles_override`, `allowed_origins`, `site_ip_allowlist`, `trusted_proxy_headers`, `trusted_proxy_cidrs`, `media_mime_denylist`) được phủ ở cả lớp schema và lớp service. Màn hình Settings đọc và lưu qua route này với cookie nonce và không bao giờ dùng `options.php`.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/status`: Đọc các dữ kiện trạng thái cho màn hình Overview, gồm `enabled`, `has_eligible_account`, `active_key_count` và `has_used_key` chỉ dưới dạng boolean và số đếm. `has_eligible_account` ở cấp site: đúng khi có ít nhất một tài khoản ứng viên trong giới hạn qua kiểm tra delegation của tài khoản bảo vệ, không phải tư cách của người gọi hiện tại. Cửa sổ giới hạn là 100 ID tài khoản ứng viên đầu tiên theo thứ tự tăng dần (tối đa 100 mỗi vai trò khi có danh sách ghi đè), nên một tài khoản đủ điều kiện nằm ngoài 100 ứng viên có thể khiến trường này là false; hãy xem đây là gợi ý trạng thái, không phải kiểm toán đầy đủ.

### 3.2 Quy Chuẩn Mã Phản Hồi HTTP (Status Codes)
- `200 OK`: Yêu cầu thành công, có dữ liệu trả về.
- `201 Created`: Tạo tài nguyên thành công (kèm dữ liệu tài nguyên mới).
- `400 Bad Request`: Dữ liệu đầu vào sai cú pháp hoặc vi phạm schema; `PUT /settings` mang thông báo cố định theo từng field trong `data.params` và không bao giờ lặp lại giá trị đã gửi.
- `401 Unauthorized`: Thiếu thông tin chứng thực hoặc chứng thực không hợp lệ.
- `403 Forbidden`: Người dùng không có quyền hạn thực hiện hành động.
- `404 Not Found`: Không tìm thấy tài nguyên tương ứng.
- `429 Too Many Requests`: Vượt quá giới hạn tần suất yêu cầu.
- `500 Internal Server Error`: Lỗi máy chủ không mong muốn (che giấu chi tiết lỗi nhạy cảm).
- `503 Service Unavailable`: Dịch vụ tạm thời không khả dụng (ví dụ: không đọc được cài đặt đã lưu hoặc nơi lưu khóa).

## MCP tool execution errors

Tools use isError=true with fixed English reason/message text. Reviewed reasons: invalid_params, forbidden, not_found, post_type_unavailable, taxonomy_unavailable, duplicate_term, invalid_state, unsupported_operation, conflict, partial_failure, restore_failed, payload_too_large, file_type_not_allowed, image_too_large, quota_exceeded, rate_limited, duplicate_comment, comments_closed, tool_unavailable, internal_error. Provider messages/data never pass through. Hidden tools retain the uniform tool_unavailable response. The reason word is bare (for example `tool_unavailable`), while the `WP_Error` code keeps the `xnetvn_agent_hub_wp_` prefix. Unknown mutation outcomes require reconciliation before retrying. See ADR-0015, ADR-0017 and ADR-0018.
