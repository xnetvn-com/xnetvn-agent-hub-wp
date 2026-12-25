# ADR-0021: Mỗi khóa thuộc về một tài khoản

- Trạng thái: Accepted (2026-12-24). Chủ dự án đã duyệt quyết định và kế hoạch
  thực hiện. Bản tiếng Anh (`docs/en/adr/0021-one-account-per-key.md`) là nguồn
  chuẩn.
- Thay thế: [ADR-0018](0018-users-policy.md) và
  [ADR-0020](0020-site-machine-principals.md).

## Bối cảnh

ADR-0020 thêm khóa website (`xns_`), thuộc về một site và không thuộc tài khoản
WordPress nào. Loại khóa này cần một loại chủ khóa thứ hai trong xác thực, chính
sách, nhật ký và trang quản trị, thêm một bảng thứ ba và một trường tác giả
riêng, vì WordPress không có người dùng nào đứng sau yêu cầu như vậy.

Site muốn tự động hóa việc biên tập có thể tạo một tài khoản thường với vai trò
cần thiết rồi cấp khóa cho tài khoản đó. Khi ấy WordPress kiểm tra từng thao tác
theo một tài khoản thật, và nhật ký ghi rõ tài khoản đó.

## Quyết định

1. Mỗi khóa MCP thuộc về đúng một tài khoản WordPress. `Authenticator`,
   `RequestScope` và chính sách chỉ biết một loại chủ khóa. Đã bỏ khóa website,
   các tuyến `/site-keys`, bảng, trang cài đặt của chúng, ability
   `list-content-authors`, trường `author` của các ability tạo bài và tải tệp, và
   khối `principal` trong `get-session-info`.
2. Token `xns_` nhận cùng lỗi 401 như mọi token sai định dạng. Phần che dữ liệu
   trong log và nhật ký, cùng bộ kiểm bộ skill, vẫn nhận ra token này, nên một
   token cũ bị lộ không bị ghi ở dạng đọc được.
3. Hai quyết định của các bản ghi bị thay thế vẫn có hiệu lực:
   - **Quản trị viên không được giữ khóa.** `DelegationEligibility` từ chối quản
     trị viên, siêu quản trị viên và tài khoản có quyền tương đương khi tạo, xoay,
     gia hạn hoặc dùng khóa.
   - **Mọi thao tác ghi phải qua danh sách cho phép và bộ lọc HTML.**
     `SafeMcpEnvelope` liệt kê các ability mà khóa được dùng, còn
     `SafeEditorialHtml` lọc nội dung khóa ghi vào, kể cả khi tài khoản được phép
     đăng HTML không lọc.
4. Các ability về người dùng mô tả trong ADR-0018 giữ đúng hành vi ghi ở đó chừng
   nào chúng còn được phát hành. Có phát hành hay không là một quyết định riêng.

## Sửa đổi — 2026-12-25: bỏ công cụ quản trị người dùng và mức Admin

WordPress.org từ chối plugin vì một dịch vụ bên ngoài quản trị được site. Chủ dự án đã quyết định ngày 2026-12-24 bỏ mười một công cụ quản trị người dùng (`create-user`, `update-user`, `set-user-role`, `set-user-status`, `send-password-reset`, `terminate-user-sessions`, `update-my-profile`, `list-users`, `get-user`, `list-roles`, `get-user-capabilities`) và mức rủi ro `admin`. Điểm 4 của quyết định trên được thay thế: pack users chỉ còn `get-my-profile`, và không công cụ MCP nào đổi tài khoản, vai trò, plugin, theme hay cài đặt site.

`RiskTier::Admin`, `allow_admin_tier`, `exposed_third_party_abilities` và cờ `third_party` đã bị bỏ, và kết quả bộ lọc cấp độ không hợp lệ bị đóng an toàn thành `destructive`. Các tên đã gỡ bị cấm vĩnh viễn trong `HardDeny`, dòng khóa đã lưu mang cấp `admin` xác thực thành `unavailable` (HTTP 503) không có ngữ cảnh xác thực, và `INV-009` từ chối mọi lệnh gọi hoặc tuyến mới trong `src/` đổi người dùng, vai trò, plugin hay theme.

Không thêm mã dọn dẹp cho bản chụp cấm cũ hay mốc thời gian đặt lại: các hàm ghi duy nhất của chúng đã bị gỡ, nên bản cài mới không bao giờ tạo chúng. Site phát triển cũ giữ chúng tới khi có người xóa tay.

## Dữ liệu

Phiên bản schema tăng từ 3 lên 4, vì hạ số sẽ khiến cơ sở dữ liệu phát triển đang
có bị từ chối. Phiên bản 4 có hai bảng: khóa và nhật ký.

Khóa website chưa từng có trong bản phát hành nào, nên không site công khai nào
có chúng; bản nâng cấp không chuyển dữ liệu và không có lệnh `DROP`. Site phát
triển từng chạy phiên bản 3 giữ lại những thứ sau cho tới khi có người xóa tay:

- bảng `{prefix}xnetvn_agent_hub_wp_site_keys` không còn dùng;
- các cột nhật ký `principal_type`, `credential_ref` và `blog_id`, cùng chỉ mục
  của chúng. Dòng do phiên bản 3 ghi vẫn giữ giá trị cũ ở đó, và
  `credential_ref` chứa mã khóa. Việc xóa dữ liệu cá nhân gỡ mã người dùng khỏi dòng
  nhật ký nhưng không động tới các cột cũ này;
- bản chụp khi cấm người dùng do khóa website lưu. Mã hiện tại từ chối chúng, nên
  quản trị viên trả lại vai trò cho tài khoản ngay trong WordPress.

Muốn quay về mã cũ sau khi nâng cấp cần làm cùng lúc ba việc: dùng lại mã cũ,
khôi phục bản sao lưu cơ sở dữ liệu trước khi nâng cấp, và xóa bộ nhớ đệm đối
tượng.

## Hệ quả

- Mỗi yêu cầu chỉ có một danh tính phải rà soát, và nhật ký luôn ghi chủ của khóa
  đã được xác minh.
- Site cần một tài khoản cho mỗi việc tự động hóa. Tài khoản đó hiện trong danh
  sách người dùng và có thể bị giới hạn, tạm khóa hoặc xóa như mọi tài khoản khác.
- Khóa không bao giờ làm được việc ngoài vai trò của tài khoản, nên muốn biên tập
  bài của tác giả khác thì cần tài khoản được phép sửa bài của người khác.
- Các lớp bảo vệ được thêm cùng lúc với khóa website vẫn giữ nguyên: danh sách cho
  phép, kiểm tra điều kiện giữ khóa, bộ lọc HTML, báo cáo nhả khóa, migration cho
  site con mới và phép chiếu cố định của nhật ký.

## Phương án đã cân nhắc

- **Giữ khóa website và ẩn trang quản lý.** Loại bỏ: loại chủ khóa thứ hai vẫn nằm
  trong mọi bước kiểm tra bảo mật.
- **Đổi khóa website thành khóa của một tài khoản ẩn.** Loại bỏ: plugin sẽ tạo ra
  một tài khoản mà không ai yêu cầu.
- **Xóa bảng và cột cũ khi nâng cấp.** Loại bỏ: không site công khai nào có chúng,
  và một bản nâng cấp có xóa dữ liệu đòi hỏi nhiều cẩn trọng hơn mức hại do phần
  còn sót gây ra.
