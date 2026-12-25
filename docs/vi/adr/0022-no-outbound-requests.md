# ADR-0022: Không tự mở kết nối mạng và mặc định an toàn cho bản cài mới

- Trạng thái: Đã chấp thuận (2026-12-26). Chủ dự án đã quyết định ngày
  2026-12-24 bỏ `upload-media-from-url` khỏi 1.0 và xuất bản máy chủ ở trạng
  thái tắt với trần `write`.
- Thay thế: phần tải từ xa, các cài đặt tải media từ xa và
  `upload-media-from-url` của [ADR-0014](0014-media-policy.md). Phần còn lại
  của ADR-0014, gồm upload raw-body có giới hạn và các công cụ media được giữ,
  vẫn có hiệu lực. Bản tiếng Anh
  (`docs/en/adr/0022-no-outbound-requests.md`) là nguồn chuẩn.

## Bối cảnh

Plugin trước đây chỉ mở kết nối ra ngoài qua `upload-media-from-url`: tải tệp
HTTPS công khai rồi lưu bằng đường upload media. ADR-0014 chấp thuận công cụ
này với transport riêng theo request, bốn cài đặt `media_remote_*` và hook URL
chỉ-từ-chối. WordPress.org yêu cầu plugin hoạt động không cần dịch vụ bên ngoài,
và chủ dự án muốn bản thân plugin không mở kết nối mạng nào.

Rà soát cùng lúc phát hiện bản cài mới mặc định `enabled` true và
`tier_ceiling` là `destructive`, nên quản trị viên chưa cấu hình site vẫn cho
phép mọi công cụ đã duyệt, kể cả xóa vĩnh viễn.

## Quyết định

1. Bỏ `upload-media-from-url` và mười ba lớp hỗ trợ: `SiteHttpPolicy`,
   `DownloadBudget`, `FetchedFile`, `NativeDnsResolver`, `PublicAddressGuard`,
   `RemoteRequestState`, `RemoteUrlPolicy`, `RequestsDownloadTransport`,
   `SafeRemoteFetcher`, `DnsResolver`, `DownloadTransport`, `RemoteFetcher` và
   `DownloadReply`. Không mã nguồn nào trong `src/`, `assets/` hay
   `uninstall.php` gọi cURL, `wp_remote_*`, `wp_safe_remote_*`, Requests, socket
   hay hàm DNS. Bất biến kho `INV-010` từ chối từng nhóm.
2. Bỏ bốn cài đặt `media_remote_*` (`media_remote_fetch_enabled`,
   `media_remote_max_bytes`, `media_remote_timeout_seconds`,
   `media_remote_max_redirects`) và hook
   `xnetvn_agent_hub_wp_remote_url_allowed`. Bỏ ba mã lý do
   `remote_fetch_disabled`, `remote_fetch_refused` và `remote_fetch_failed`.
3. `get-media-upload-limits` không còn trả `remote_fetch_enabled` hay
   `remote_fetch_max_bytes`. Công cụ trả `max_upload_bytes`,
   `data_upload_max_bytes`, `pixels_max` và `allowed_mime_types`.
4. Máy chủ mặc định đóng: `WpSiteSettings::DEFAULTS` đặt `enabled` false và
   `tier_ceiling` là `write`. Bản cài mới không lưu option cài đặt và từ chối
   mọi lệnh gọi MCP có khóa hợp lệ cho tới khi quản trị viên bật máy chủ. Nâng
   trần lên `destructive` vẫn là lựa chọn rõ ràng của quản trị viên. Khóa có
   cấp cao hơn trần đã lưu bị từ chối.
5. Không thêm mã migration cho cài đặt đã lưu còn chứa các khóa đã bỏ. Khóa đã
   lưu nằm ngoài mặc định đã duyệt làm mọi lượt đọc cài đặt đóng an toàn bằng
   `StorageException`; chưa site thật nào dùng plugin, và các site lab xóa bốn
   khóa trước khi cập nhật mã. Site phát triển phải tự xóa các khóa đó.
6. Bản thân plugin không khởi tạo yêu cầu HTTP ra ngoài. Bài kiểm thử tích hợp
   chạy toàn bộ 50 công cụ, các trang quản trị và cron, đếm mọi lệnh gọi HTTP có
   mã production của plugin trong ngăn xếp. `plugin_origin` đếm lệnh do mã plugin
   khởi tạo và phải bằng 0. `plugin_any` giữ số đếm toàn ngăn xếp; lệnh duy nhất
   được phép là yêu cầu oEmbed của lõi WordPress đi qua phần render REST của lõi
   bên trong `rest_do_request`, do plugin không khởi tạo. Một lệnh
   `wp_remote_get` trực tiếp tạm thời trong mã plugin phải làm bài kiểm thử đỏ
   với `plugin_origin=1`.
7. Bỏ bộ kiểm thử mạng riêng (script composer `test:network`, các ca
   pinned-transport và remote-fetch, runner mạng, fixture tải và cấu hình
   PHPUnit riêng) cùng fixture ảnh của nó. Ma trận HTTP, bộ integration
   Multisite và các ma trận lab role/SEO mạng vẫn giữ.

## Thay đổi hợp đồng và dữ liệu

- Ability: 51 xuống 50. Pack media còn sáu công cụ thay vì bảy. Envelope MCP
  tĩnh cho phép 49 ability biên tập và hệ thống đã duyệt cộng
  `xnetvn/get-my-profile`, tổng cộng 50.
- Cài đặt: bỏ bốn khóa. Mặc định xuất bản đổi từ `enabled=true` và
  `tier_ceiling=destructive` sang `enabled=false` và `tier_ceiling=write`. Cài
  đặt đã lưu giữ nguyên giá trị và vẫn hoạt động.
- `get-media-upload-limits`: bỏ hai trường.
- Lý do: bỏ ba mã `remote_fetch_*`.
- Hook: bỏ `xnetvn_agent_hub_wp_remote_url_allowed`.
- Dữ liệu: không đổi schema và không có migration.

## Hệ quả

- Plugin không còn đường mã tải từ xa và không thể tải tệp từ xa cho client MCP.
  Upload media vẫn khả dụng từ dữ liệu base64 chuẩn có giới hạn qua REST
  attachment của lõi.
- Bản cài mới không trả lời lệnh gọi MCP nào, kể cả đọc, cho tới khi quản trị
  viên bật máy chủ và chọn trần site.
- Site phát triển hoặc lab đã lưu các khóa đã bỏ sẽ đóng an toàn cho tới khi
  xóa các khóa đó; đây là chủ đích, và không có tự động ghi lại để che chính
  sách cũ.
- Bất biến và bài kiểm thử đếm ngăn mã mạng ra ngoài quay lại âm thầm. Con số
  skip mong đợi của cổng độ bao phủ không đổi.
