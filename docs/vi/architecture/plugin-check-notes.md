# Nghiệm thu Plugin Check

Plugin Check 2.1.0 được cài từ WordPress.org ngày 2026-10-04. Chạy kiểm tra trên ZIP production đã cài thay vì thư mục thử nghiệm phát triển chứa các bản phân phối thượng nguồn đã tải. Chất lượng nguồn được bao phủ riêng bằng WPCS, PHPCompatibility, PHPStan và kiểm thử.

Phát hiện ban đầu trong gói: languages/.gitkeep là tệp ẩn bị cấm; Code of Conduct cộng đồng là metadata phát hành không cần thiết; Tested up to 6.9 thấp hơn dòng ổn định hiện tại. Danh sách loại trừ phát hành hiện loại .gitkeep và CODE_OF_CONDUCT.md. Kiểm thử tích hợp thực tế đạt trên WordPress 6.9 và 7.1.2 trước khi đặt Tested up to 7.1 (header readme dùng dòng major, không có thành phần patch).

Cảnh báo đặt tên vẫn hiển thị và không bị chặn: các lần chạy đã ghi nhận dùng tên sản phẩm trước đây và đếm thuật ngữ `wordpress`. Tên đã chốt xNetVN Agent Hub WP loại bỏ thuật ngữ đó, nhưng `wp` trong tên, readme và slug vẫn là cảnh báo dự kiến mà lần chạy lại của Task 6 phải xác nhận lại; cảnh báo này chưa được quan sát dưới tên mới. Mã của bộ kiểm tra ghi rõ wp được phép nhưng có cảnh báo. Hướng dẫn 17 cấm nhãn hiệu dự án khác là thành phần duy nhất hoặc đầu tiên của slug; slug cố định bắt đầu bằng xnetvn. Bằng chứng này không xác lập quyền sử dụng nhãn hiệu hoặc sự chấp thuận của WordPress.org. Giữ tên và slug đã được chủ sở hữu duyệt; rà soát thư mục plugin vẫn là cửa phát hành bên ngoài. Xem xét lại nếu người rà soát thư mục yêu cầu đổi.

Bootstrap không gọi load_plugin_textdomain. Chuỗi giao diện chỉ được dịch tại hook hiển thị và dùng text domain cố định; kiểm tra gói đã cài là bằng chứng nghiệm thu U8. Không đưa vào bộ tải text domain thủ công cho plugin hướng tới WordPress.org.

Checkpoint đóng gói ngày 2026-10-05 được kích hoạt với vendor chỉ dành cho production trong bản cài WordPress 7.1.2 riêng. Plugin Check 2.1.0 báo 0 lỗi và 21 cảnh báo hiển thị: 12 phát hiện đầu vào/unslash, 6 phát hiện cơ sở dữ liệu khi gỡ cài đặt và 3 phát hiện đặt tên. Đầu vào bearer/socket/origin chính xác được xác thực mà không viết lại văn bản chung; metadata được giới hạn/che trước lưu trữ. Gỡ cài đặt dùng truy vấn bảng/option thuộc sở hữu đã chuẩn bị và API xóa WordPress thay vì cache bản chụp xóa. Các phát hiện vẫn hiển thị để reviewer đánh giá; kiểm tra quy chuẩn/bảo mật tĩnh và rà soát nguồn độc lập là bằng chứng riêng. Báo cáo này không phải phê duyệt WordPress.org hay nghiệm thu M1 đầy đủ.

## Cảnh báo ghi nhận ngày 2026-11-04

Lần chạy gói ngày 2026-11-04 dùng Plugin Check 2.1.0 trên ZIP phát hành do `composer build` tạo, báo 0 lỗi và 23 cảnh báo. Lần chạy này diễn ra trước khi đổi tên hiển thị, nên các cảnh báo đặt tên của nó mô tả tên cũ. Mọi nhóm được ghi nhận dưới đây; cả 23 cảnh báo vẫn hiển thị trong báo cáo.

| Phát hiện | Số lượng | Cách xử lý |
|---|---|---|
| `WordPress.Security.ValidatedSanitizedInput` thiếu unslash/sanitize | 12 | Đầu vào bearer, socket và Origin chính xác được xác thực mà không viết lại văn bản chung; `HTTP_USER_AGENT` và IP/UA kiểm toán được giới hạn trước khi dùng. Chỉ sửa khi kiểm thử hành vi chứng minh thay đổi an toàn; nếu không, giữ cảnh báo hiển thị kèm bằng chứng này. |
| Truy vấn trực tiếp `WordPress.DB.*` trong `uninstall.php` | 6 | Chỉ nằm trong gỡ cài đặt; bảng, option và user meta thuộc sở hữu plugin được xóa bằng truy vấn đã chuẩn bị và API xóa WordPress. Giữ hiển thị. |
| `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` | 2 | Dương tính giả: `src/Abilities/Packs/Taxonomy/TaxonomySchemas.php:161` và `src/Abilities/Packs/Users/UserSchemas.php:264` là định nghĩa thuộc tính schema, không phải lệnh gọi `get_posts()`. Giữ hiển thị kèm bằng chứng dòng này. |
| `trademarked_term` | 3 | Ba cảnh báo đã ghi nhận đến từ tên cũ, vốn chứa thuật ngữ `wordpress`. Sau khi đổi tên, cảnh báo dự kiến là `wp` trong tên, readme và slug; lần chạy lại của Task 6 phải xác nhận lại vì cảnh báo này chưa được quan sát dưới tên đã chốt. `wp` được phép nhưng có cảnh báo; ghi nhận và không chặn. Slug giữ `xnetvn-agent-hub-wp`, và rà soát WordPress.org vẫn có thể nêu thuật ngữ này. |

Bộ chạy gói cài Plugin Check từ WordPress.org khi site gói biệt lập không có sẵn, sau đó yêu cầu phiên bản 2.2.0 và từ chối mọi phiên bản khác cho tới khi phiên bản đó được ghi nhận và rà soát. Chạy lại kiểm tra bằng:

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" sync
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- bash -lc 'cd /work && composer build && XNETVN_PACKAGE_BACKUP_PATH=<backup> XNETVN_PACKAGE_BACKUP_SHA256=<sha256> bash infra/remote/check-package.sh /work/dist/xnetvn-agent-hub-wp-1.0.0.zip wp69'
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- bash -lc 'cd /work && XNETVN_PACKAGE_BACKUP_PATH=<backup> XNETVN_PACKAGE_BACKUP_SHA256=<sha256> bash infra/remote/check-package.sh /work/dist/xnetvn-agent-hub-wp-1.0.0.zip wp71'
```

Chạy WordPress 6.9 trước, rồi 7.2. Tham số thứ hai chọn bản core và tiền tố bảng biệt lập: `wp69` sao chép core của site WordPress 6.9, còn `wp71` sao chép core WordPress 7.2 trong image toolbox. Bỏ qua sẽ mặc định `wp71` để tương thích. Bộ chạy in cả hai phiên bản core và dừng khi có phiên bản không đúng mong đợi.

Bản ghi này không phải phê duyệt của WordPress.org.

Nguồn chính thức, đã xác minh ngày 2026-10-04:
- https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/
- https://wordpress.org/plugins/plugin-check/
- https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/

## Plugin Check 2.2.0 và WordPress 7.2

Ngày 2026-12-17, API thông tin plugin chính thức của WordPress.org báo cáo phiên bản `2.2.0`, `requires` `6.3`, `tested` `7.0.9`, `requires_php` `7.4`, và URL tải xuống https://downloads.wordpress.org/plugin/plugin-check.2.2.0.zip; URL tải xuống trả về HTTP 200. Ghim bộ kiểm tra gói trong lab tại `infra/remote/check-package.sh` nay yêu cầu phiên bản 2.2.0 và từ chối mọi phiên bản khác. Các bản ghi Plugin Check 2.1.0 có ngày ở trên vẫn là lịch sử của các lần chạy đó. Mục "Cảnh báo ghi nhận ngày 2027-01-02" ghi lần chạy gói đầu tiên dưới 2.2.0.

Tương thích WordPress 7.2 đã được chứng minh trước khi đặt `Tested up to: 7.2`. Ngày 2026-12-17, trên commit main đóng băng `6d11fc5c7fa78218047b9553fc3f81c08b20de8e`, bộ kiểm thử tích hợp đạt với `XNETVN_TEST_MULTISITE=0` (531 kiểm thử, 11483 khẳng định, 20 bỏ qua) và `XNETVN_TEST_MULTISITE=1` (531 kiểm thử, 11660 khẳng định, 1 bỏ qua); cả hai lần chạy thoát 0 và `wp core version` in `7.2` trước và sau mỗi lần chạy.

Nguồn chính thức, đã xác minh ngày 2026-12-17:
- https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=plugin-check
- https://downloads.wordpress.org/plugin/plugin-check.2.2.0.zip

## Đánh giá báo cáo nghiêm ngặt

`infra/remote/check-package.sh` yêu cầu Plugin Check xuất `strict-json` với các trường `file,line,column,type,code,message` rồi chuyển báo cáo cho `bin/check-plugin-check-report.py`. Mọi lỗi đều làm lần chạy dừng. Mỗi nhóm cảnh báo cùng tệp và cùng mã cần một mục trong `infra/remote/plugin-check-allowed-warnings.json` với đúng số lượng và một lý do đã rà soát. Báo cáo rỗng, văn bản thừa quanh báo cáo, số lượng khác và mục không có cảnh báo tương ứng cũng làm lần chạy dừng. `composer check:plugin-check` chạy phần tự kiểm thử của bộ phân tích.

Plugin Check 2.2.0 chỉ bật các kiểm tra lúc chạy khi `plugin check` đứng ngay sau `wp` trên dòng lệnh; nếu có tùy chọn đứng trước, các kiểm tra đó bị bỏ qua mà không có thông báo. Bộ chạy đặt tùy chọn ở cuối và trước hết yêu cầu một kiểm tra lúc chạy, lệnh này thất bại khi kiểm tra lúc chạy bị tắt. Các lần chạy trước của script này trên lab đặt tùy chọn ở đầu, nên theo mã nguồn của bộ kiểm tra chúng chỉ bao phủ kiểm tra tĩnh.

Danh sách cảnh báo để trống ở lần chạy đầu, nên lần chạy đó bị từ chối đúng như dự kiến. Các nhóm của nó được đối chiếu với mã nguồn rồi mới đưa vào danh sách, mỗi nhóm kèm một lý do.

## Cảnh báo ghi nhận ngày 2027-01-02

Ngày 2027-01-02, ZIP phát hành dựng từ commit `df587e1a45a4deecaf3b99b66fb7e05067e8664f` (sha256 `affb48224d19528aee1e528256bb6b64ba6e22057db3663c74ab19afc2135de4`) được kiểm tra bằng Plugin Check 2.2.0, gồm kiểm tra tĩnh và kiểm tra lúc chạy, trên WordPress 6.9 và WordPress 7.2. Cả hai lần chạy báo 0 lỗi và cùng 25 cảnh báo trong 17 nhóm. Các kiểm tra lúc chạy không thêm cảnh báo nào.

| Phát hiện | Số lượng | Cách xử lý |
|---|---|---|
| `WordPress.Security.ValidatedSanitizedInput` thiếu unslash/sanitize | 11 | `AuditLogger.php` 2, `Authenticator.php` 3, `HeaderExtractor.php` 2, `KeyService.php` 2, `RouteGate.php` 2. Địa chỉ IP và Origin được xác thực, user agent được giới hạn và che, còn thông tin xác thực được so sánh chính xác. |
| `WordPress.DB.*` trong `uninstall.php` | 8 | Ba câu lệnh đã chuẩn bị bị tính là truy vấn trực tiếp và không cache; hai phát hiện còn lại là việc xóa bảng và một truy vấn user meta có giới hạn. |
| Lượt đọc cơ sở dữ liệu trong `src/Persistence/StoredOption.php` | 2 | Một lượt đọc đã chuẩn bị xác nhận option thật sự không có. |
| `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` | 1 | Dương tính giả: một thuộc tính schema trong `TaxonomySchemas.php`, không phải tham số truy vấn. |
| `trademarked_term` | 3 | `wp` trong tên plugin (tệp chính và readme) và trong slug. |

Thông báo `trademarked_term` nói rằng hoàn toàn không được dùng `wp`, trong khi mã nguồn của chính bộ kiểm tra đó liệt kê `wp` là được phép kèm cảnh báo và chỉ báo ở mức cảnh báo. Tên và slug giữ nguyên như chủ sở hữu đã duyệt. Người rà soát thư mục plugin sẽ quyết định, và bản ghi này không dự đoán câu trả lời của họ.

Các mục chính xác nằm trong `infra/remote/plugin-check-allowed-warnings.json`. Lần chạy này không phải phê duyệt của WordPress.org.

## Danh tính của yêu cầu MCP

`src/` gọi `wp_set_current_user` tại một nơi duy nhất, `rest_result()` trong `src/Auth/Authenticator.php`, trên bộ lọc `rest_authentication_errors`. Lời gọi chỉ giới hạn ở route MCP: phương thức trả nguyên kết quả trước đó khi `RouteMatcher::is_mcp_route()` là false hoặc khi một kiểm tra khác đã từ chối yêu cầu. Trước thời điểm này WordPress có thể đã lưu tạm một người dùng từ cookie đăng nhập, nên phương thức thay người dùng đó bằng chủ sở hữu đã xác minh của khóa bearer, hoặc bằng người dùng 0 khi khóa bị từ chối.

Danh tính chỉ tồn tại trong yêu cầu này. Plugin không tạo cookie đăng nhập và không tạo phiên: bất biến `INV-011` trong `bin/check-repo-invariants.sh` từ chối lời gọi `wp_set_auth_cookie` hoặc `wp_signon` trong `src/`. `test_identity_is_reset_after_failure` trong `tests/Integration/AuthenticatorTest.php` bao phủ việc chuyển từ khóa được chấp nhận sang khóa đã thu hồi.
