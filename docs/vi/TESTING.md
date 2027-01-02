# Hướng Dẫn Kiểm Thử & Đảm Bảo Chất Lượng (Testing Guide)

> **Tài liệu hướng dẫn quy trình kiểm thử toàn diện, phương pháp TDD, ma trận kiểm thử và công cụ tự động hóa của xNetVN Agent Hub WP.**

---

## 1. Chiến Lược Kiểm Thử (Testing Strategy & Pyramid)

Dự án áp dụng mô hình Kim Tự Tháp Kiểm Thử (Test Pyramid) nghiêm ngặt với phương châm: **Kiểm thử là công dân hạng nhất (First-Class Citizen) của mã nguồn**.

```
          /\
         /  \     End-to-End Tests (10%)
        /    \    - Playwright Browser Tests (Admin UI, WCAG 2.2 AA)
       /──────\   - Real MCP Client Execution (Claude Desktop, etc.)
      /        \
     /          \  Integration Tests (20%)
    /            \ - WP-PHPUnit với WordPress 6.9 & 7.1.2
   /──────────────\ - Multisite, MySQL Transaction, REST Gate
  /                \
 /                  \ Unit Tests (70%)
/                    \- PHPUnit 9.6, Brain Monkey, Mockery
/──────────────────────\- Pure Domain, Crypto, Policy, Contracts
```

- **Mục tiêu Code Coverage (được ép bởi `.github/scripts/CoverageGate.php`, ADR-0019):**
  - Tối thiểu **90%** coverage cho các tầng cốt lõi `Domain`, `Auth`, `Policy`.
  - Tối thiểu **80%** coverage gộp toàn dự án cho mọi pull request, trừ pull request chỉ đổi tài liệu khớp danh sách cho phép rõ ràng; các pull request đó được miễn thu thập coverage và không bao giờ tuyên bố có số đo.
  - Tối thiểu **70%** cho từng suite integration và **90%** cho `unit.Domain` và `unit.PureAuth`.
  - Không số đo nào được thấp hơn baseline đã ghi tại `.github/coverage/M1-lines.json`.
  - Suite unit không có sàn tổng tuyệt đối; đây là một trong năm suite, còn các suite integration mới chạy runtime WordPress.
- **Tiêu chuẩn kiểm thử:**
  - Không có cảnh báo hoặc lỗi nào bị bỏ qua.
  - Phân tích tĩnh: **PHPStan Level 8 không baseline** (0 lỗi).
  - Định dạng chuẩn WordPress: **PHPCS WordPress-Extra + WordPress-Core + WordPress-Docs**.
  - Tương thích phiên bản: **PHPCompatibilityWP** (kiểm tra PHP 7.2 cho tệp Bootstrap, PHP 8.2 cho toàn bộ plugin).

---

## 2. Các Bộ Kiểm Thử (Test Suites)

### 2.1 Unit Tests (Kiểm Thử Đơn Vị)

- **Vị trí:** `tests/Unit/`
- **Công cụ:** PHPUnit 9.6 + Brain Monkey + Mockery.
- **Mục đích:** Kiểm tra logic nghiệp vụ thuần túy, tính toán mật mã (KeyGenerator, KeyHasher, Pepper), phân giải quyền hạn (TierResolver, Policy), xác thực định dạng token và mô phỏng lỗi.
- **Lệnh chạy:**
  ```bash
  composer test:unit
  ```

### 2.2 Integration Tests (Kiểm Thử Tích Hợp)

- **Vị trí:** `tests/Integration/`
- **Công cụ:** `wp-phpunit/wp-phpunit` trên cơ sở dữ liệu WordPress thực tế.
- **Mục đích:**
  - Kiểm tra vòng đời khởi động của plugin (`PluginBootTest.php`).
  - Kiểm tra tương tác cơ sở dữ liệu thực với bảng `$wpdb` (`PersistenceTest.php`).
  - Kiểm tra giao dịch luân chuyển khóa nguyên tử trên MySQL InnoDB (`RotationAtomicityTest.php`).
  - Kiểm tra cơ chế khóa chống xung đột (`WpOwnerLock`).
  - Kiểm tra môi trường đơn site (Single site) và đa site (Multisite Network, `MultisiteTest.php`).
  - Kiểm tra xuất và xóa dữ liệu cá nhân theo GDPR (`AuditPrivacyTest.php`).
- **Lệnh chạy (Remote Test Lab `toolbox`; chạy đơn site rồi multisite):**
  ```bash
  composer test:integration
  XNETVN_TEST_MULTISITE=0 composer test:integration
  XNETVN_TEST_MULTISITE=1 composer test:integration
  ```
  `composer test:integration` chạy `bin/test-integration.sh`, ủy thác cho `toolbox` của lab ngoài CI. Xem thiết lập lab ở §4.
- **Xóa vĩnh viễn phải được bật rõ ràng (`XNETVN_ALLOW_DESTRUCTIVE_INTEGRATION`):** `test_purge_cutoff_requires_opt_in` luôn chạy. Khi không có biến này, test không bao giờ thực thi `purge-comments` và khẳng định không dòng nào thuộc diện purge bị xóa; với giá trị `1`, test chạy purge và khẳng định cả hai dòng đều bị xóa, mỗi dòng đúng một lần. Thư viện CI dùng một lần (`WP_TESTS_DIR` bằng `/wordpress-phpunit`) được coi là đã bật. Hãy đặt biến bên trong lệnh của container: `bin/test-integration.sh` chỉ chuyển tiếp `WP_MULTISITE`, nên giá trị đặt trước `composer test:integration` không bao giờ tới lab.
  ```bash
  RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- env XNETVN_ALLOW_DESTRUCTIVE_INTEGRATION=1 bash /work/infra/remote/run-integration.sh 6.9 --filter test_purge_cutoff_requires_opt_in --fail-on-empty-test-suite
  ```

### 2.3 Contract Tests (Kiểm Thử Hợp Đồng)

- **Vị trí:** `tests/Contract/`
- **Mục đích:** Đảm bảo các gói chức năng (Ability Packs) luôn tuân thủ nghiêm ngặt giao ước `AbilityPack` và `AbilitySpec`.
- **Lớp kiểm tra mẫu:** `PackContractTestCase.php`.

### 2.4 End-to-End & Accessibility Tests (E2E & WCAG)

- **Vị trí:** `tests/E2E/`
- **Công cụ:** Playwright Test Runner + `@axe-core/playwright`.
- **Mục đích:**
  - Kiểm tra giao diện người dùng trên trình duyệt thật: Quản lý khóa API tại trang Profile và Admin Dashboard.
  - Mục tiêu **WCAG 2.2 Level AA**: Tương phản màu, điều hướng bàn phím, nhãn form cho trình đọc màn hình. Kết quả axe chỉ là tín hiệu, không tự nó chứng minh tuân thủ WCAG (xem §5).
  - Kiểm tra kết nối thực tế từ các MCP Client mẫu (`McpClient.php`, `real-clients.py`).
- **Lệnh chạy:**
  ```bash
  npm run test:e2e
  ```
  Dạng lab của lệnh này ở §4. Chạy từng site một với `--base-url "$UI_BASE_URL"`; lặp cho site thứ hai. `UI_BASE_URL` là địa chỉ HTTPS từ handoff của lab (không phải URL production, không commit).

### 2.5 Packaging & Plugin Check Tests

- **Vị trí:** `tests/Packaging/` & `bin/`
- **Mục đích:**
  - Đóng gói file `.zip` phát hành sản phẩm và xác minh danh sách tệp không chứa mã thừa, development dependencies hoặc file rác.
  - Chạy công cụ kiểm tra tiêu chuẩn WordPress chính thức (`Plugin Check`).
- **Lệnh chạy:**
  ```bash
  composer test:packaging
  ```

### 2.6 Ma Trận HTTP (HTTP Matrix Tests)

- **Vị trí:** `infra/remote/run-http-matrix.sh`, `tests/E2E/http-matrix.php`.
- **Mục đích:** Chạy ma trận HTTP bảo mật (Origin, TLS, auth, rate limit) trên stack lab. Bộ kiểm thử mạng riêng đã bị gỡ cùng công cụ tải từ xa; dùng bộ integration Multisite ở §2.2 cho hành vi mạng.
- **Lệnh chạy (Remote Test Lab `toolbox`):**
  ```bash
  composer test:http
  ```

### 2.6.1 Kiểm Thử Vòng Đời Bình Luận (Giữ Lại)

- **Vị trí:** `infra/remote/run-comments-review.sh`, `tests/E2E/comments-review.php` và `tests/E2E/comments-review-fixture.php`.
- **Mục đích:** Chạy mười ability bình luận qua MCP HTTPS thật: tạo, đọc, liệt kê, đếm, trả lời, sửa, duyệt, hold, spam, unspam, trash, untrash, bulk moderation, xóa và purge.
- **Giữ lại:** `wp69` giữ bình luận review ở approved, hold, spam và trash và không gọi purge; pha CMT-09 chỉ audit read-only và xóa sentinel đích danh. `wp71` khôi phục mọi review spam/trash, audit lại ngay trước từng lệnh purge và chặn purge khi còn review, sentinel hoặc ứng viên lạ. Chỉ bình luận disposable được đánh dấu rõ mới được xóa; journal ghi từng lần xóa có chủ đích. WordPress tự làm trống thùng rác sau `EMPTY_TRASH_DAYS` ngày. Bước chuẩn bị chỉ chấp nhận một bình luận review bị thiếu khi nhật ký các lần chạy ghi trạng thái cuối của nó là thùng rác và đã quá số ngày đó kể từ lần ghi đầu tiên của chuỗi trạng thái thùng rác ấy, đồng thời liệt kê nó trong báo cáo là `expired_review`; mọi bình luận review bị thiếu khác đều làm lần chạy dừng lại. Nhật ký không cho biết ai đã xóa bình luận.
- **Lệnh chạy (Remote Test Lab `toolbox`):**
  ```bash
  bash /work/infra/remote/run-comments-review.sh wp69
  bash /work/infra/remote/run-comments-review.sh wp71
  ```
  Chạy `wp69` trước `wp71`. Trong toolbox lab, báo cáo nằm ở `/work/.local/comments-review/<site>/<run_id>/`; bản trên máy host ở `.local/comments-review/<site>/<run_id>/`.
- **Giới hạn:** Bộ này không thay thế các cổng nghiệm thu multisite, rate-limit, Origin/TLS, real-client hoặc production.

### 2.7 Ánh Xạ Bộ UI (Bao Phủ Luồng)

Mỗi hành vi UI trong [Tiêu Chuẩn UI/UX](standards/ui-ux-standards.md) ánh xạ tới một file Playwright focused. Lọc theo tag đã nêu; pass focused không thay thế nghiệm thu P13 đầy đủ ở §5.

| Bộ | File spec | Bao phủ |
|---|---|---|
| UI-FX | `tests/E2E/ui-fixture.spec.js` | Đăng nhập fixture, ownership/quota, khôi phục settings, reflow `390px`, khớp dataset. |
| UI-COM | `tests/E2E/ui-common.spec.js` | Điều hướng thống nhất, một heading, loading/error/retry, hướng dẫn phiên, reflow/`320px`, RTL, style có phạm vi, an toàn artifact. |
| UI-OV | `tests/E2E/ui-overview.spec.js` | Bắt đầu, sao chép endpoint, field `Unavailable`, retry lỗi, chẩn đoán header (chỉ có/không), reflow/focus/contrast. |
| UI-TL | `tests/E2E/ui-tools.spec.js` | Tìm catalog theo tên, lọc toolset/tier kết hợp AND, trạng thái rỗng, liệt kê metadata (không có hành động chạy). |
| UI-KY | `tests/E2E/ui-keys.spec.js` | Lọc theo phạm vi, từ chối chéo chủ, chặn mutation trùng, đúng câu kết quả chưa xác định không gửi request thứ hai, dialog khóa một lần (chỉ "I have saved the key" đóng; Escape và bấm ra ngoài không đóng), xóa khi đóng/`pagehide`/lỗi, mật khẩu cho tier destructive, Enter ở hồ sơ không gửi form và liên kết tạo tài khoản cho quản trị. |
| UI-AC | `tests/E2E/ui-activity.spec.js` | Phạm vi owner/field gọn, đổi giờ địa phương sang UTC kèm ghi chú múi giờ, chặn khoảng ngược, phân trang, render text-only, từ chối quản trị. |
| UI-ST | `tests/E2E/ui-settings.spec.js` | Field nhóm kèm biên, mode ghi đè role, lỗi theo field từ `data.params` giữ giá trị đã nhập, không lặp giá trị, câu thùng rác, cảnh báo thay đổi chưa lưu, reflow/focus, từ chối quản trị. |
| UI-HP | `tests/E2E/ui-help.spec.js` | Bốn bước hướng dẫn, sao chép endpoint, fallback khi clipboard bị từ chối, gỡ sự cố bằng bàn phím, reflow/focus/contrast. |
| UI-NT | `tests/E2E/ui-notices.spec.js` | Thông báo môi trường kèm nguyên nhân và bước tiếp theo, chặn theo capability, reflow/focus/contrast. |
| UI-A11Y | `tests/E2E/ui-a11y.spec.js` | Từng màn hình: axe WCAG 2.2 A/AA, thu phóng 200% và 400%, phải-sang-trái, đi hết bằng bàn phím, viền focus, hộp thoại khóa, lỗi console. Cần fixture giao diện và mu-plugin chỉ dùng trên lab ở dưới. |

Hai file hỗ trợ `tests/E2E/admin.spec.js` (smoke admin và axe) và `tests/E2E/ui-artifacts.spec.js` (quét artifact dạng credential) không tính trong mười bộ UI trên.

### 2.8 Chiến Dịch Nghiệm Thu MCP Theo Vai Trò Và Nội Dung SEO

- **Vị trí:** `tests/E2E/role-seo-acceptance.php` (manifest, verifier và quét artifact), `infra/remote/run-role-seo-acceptance.sh` (runner chiến dịch) và các runner nhóm `infra/remote/run-role-seo.sh`, `infra/remote/run-role-seo-network.sh` và `infra/remote/run-role-seo-network-matrix.sh`.
- **Công cụ:** harness MCP bằng PHP do dự án sở hữu (`tests/E2E/RoleSeoHarness.php`, `tests/E2E/McpClient.php`) qua HTTPS thật với adapter đã cài. WP-CLI chỉ seed fixture, đo hậu điều kiện và dọn dẹp; nó không bao giờ thay một lệnh MCP end-to-end.
- **Mục đích:** gom ca của mọi nhóm vai trò và SEO của một chiến dịch (fixture, permissions, content, media, lifecycle, stability, network) vào một report an toàn rồi đối chiếu với manifest kỳ vọng của chiến dịch đó.
- **Chỉ MCP:** chiến dịch không điều khiển trình duyệt. Admin UI, theme frontend, indexing của Google và phát hành không bao giờ được đánh dấu hoàn thành nhờ nó, và một lượt chỉ pass integration không bao giờ được đọc là MCP end-to-end.
- **Ngữ nghĩa vai trò:** các actor `administrator`, `editor`, `author`, `contributor` và `subscriber` mang scope khoá read, write và destructive. Scope chỉ thu hẹp quyền của user hiện tại, không bao giờ cấp quyền mới. Một lượt từ chối chỉ tính là pass khi lớp từ chối khớp kỳ vọng và không có ghi ngoài ý muốn; lỗi schema hoặc lỗi wire không bao giờ được đọc là từ chối phân quyền.
- **Target:** `wp69` (WordPress 6.9), `wp71` (WordPress 7.2 theo manifest phiên bản core; nhãn `7.1.2` là tên fixture tương thích của thư viện kiểm thử) và multisite `network-main` cùng `network-child` (WordPress 7.1.2).
- **URL network:** phase network dùng domain canonical của `rtl.py plan` và `rtl.py handoff` mới nhất (ví dụ `https://xnetvn-agent-hub-wp-wpnetwork.vm-2-215.local`). Alias `.sslip.io` không phải target: WordPress multisite chuyển hướng nó về home của mạng và làm mất path của blog, nên site con `/ui-second/` sẽ không tới được. Mọi lệnh network chạy bằng domain canonical.
- **Khôi phục có số đo:** mọi report của nhóm mang bộ đếm của site thuộc sở hữu trước và sau lượt chạy, kèm băm settings và cron, để verifier phân biệt rò owned với lệch `cron_digest`. Report gộp của nhóm `network` mang bộ đếm của **cả hai blog** và **cả hai phần**; một khối counts rỗng sẽ để lại việc khôi phục owned của nhóm đó không có số đo.
- **Cron và quota có kiểm soát:** fixture đã sở hữu chụp settings, cron digest và upload quota của site thuộc sở hữu trước khi seed và khôi phục sau nhóm. Chiến dịch không nâng quota, cron hay trần của site lab, và chỉ tắt đúng drop-in cache mà chính nó bật.
- **Metric:** report đếm ca theo vai trò, target, chế độ scope và biến thể, kèm p50, p95, p99, giá trị lớn nhất và số mẫu của từng bucket độ trễ, delta bộ nhớ đỉnh theo actor, số vòng ổn định và cờ không rò dữ liệu. Metric chưa đo được giữ nguyên là `unavailable`; không bao giờ thay bằng 0 và không suy ra tải production.
- **An toàn report:** report chỉ giữ id ca, vai trò, target, trạng thái và reason trong allowlist, số lượng, thời gian và kiểm boolean. Nó không giữ giá trị argument, body response, body bài, cookie, bearer token, hash credential hay đối số thô. Verifier quét mọi artifact của chiến dịch bất kể đuôi tệp, và một lượt từ chối không bao giờ in đoạn khớp.
- **Bao phủ trên hai blog của network:** cả hai phase đều chạy đúng các tệp ma trận B–E. Phase network chạy chúng **một lần cho mỗi blog** qua `infra/remote/run-role-seo-network-matrix.sh`, **từng blog một lượt** vì hai blog dùng chung bảng network, rồi chạy ma trận network của nhóm network. Vì vậy mỗi blog có đúng số ca B–E như site single (permissions 53, content 48, media 53, lifecycle 35, tổng 189 ca mỗi blog) cộng thêm các ca của nhóm network.
- **Gate mở:** một ca đỏ, hoặc một cờ cleanup đỏ mà nguyên nhân đã được đo, có thể được khai là gate mở của một phiếu khác. Danh sách gate **luôn** lấy từ mã của verifier, không bao giờ từ manifest, nên một chiến dịch không thể làm im tiếng ca đỏ của chính nó; mỗi gate trỏ tới **một phiếu có thật** trong kho phiếu cục bộ (`.local/docs/en/issues/`) và một khóa hẹp; một cờ cleanup chỉ là gate khi các bộ đếm owned và `settings_digest` không đổi, chỉ `cron_digest` đổi, và nhóm đó nằm trong danh sách của phiếu đó. Chủ sở hữu của một gate còn phải **đang mở**: verifier đọc trạng thái trong tệp phiếu và chỉ áp dụng gate khi phiếu đó còn mở, nên gate của một phiếu đã đóng không bao giờ che ca đỏ của chiến dịch. Verifier báo từng gate riêng kèm chủ sở hữu và không bao giờ tính nó là đạt của chiến dịch này, còn ca đỏ không được khai vẫn là lỗi của chiến dịch này và lệnh kiểm tra thoát khác 0.
- **Report root:** `prepare` và `verify` từ chối report root nằm trong thư mục mà mọi người đều ghi được mà không có bit sticky (ví dụ `/tmp` trên máy không có sticky bit), vì người khác có thể thay thế artifact. Hãy dùng thư mục trong dự án, ví dụ `.local/remote-test/role-seo/<campaign>`.
- **Runbook lab cho phase network:** domain canonical của network không có bản ghi DNS trong container toolbox, nên runner nghiệm thu thêm một dòng cho domain đó vào hosts file của container đó, trỏ về host của lab theo plan mới. Thay đổi này chỉ nằm trong container của dự án này, không đụng server, firewall, Traefik hay Swarm, và mất khi container được dựng lại. Runner trình duyệt của lab làm đúng việc đó bằng `--add-host`.
- **Manifest phiên bản core:** `tests/Fixtures/lab-core-versions.json` là nguồn đã rà soát duy nhất về phiên bản WordPress core được duyệt cho từng site lab, được đọc qua `tests/Support/LabCoreVersions.php` (`LabCoreVersions`); manifest thiếu hoặc sai định dạng, hoặc phiên bản site khác giá trị trong manifest, đều bị từ chối trước mọi hành động fixture và không bao giờ suy ra từ giá trị quan sát được. Các tên `6.9` / `7.1.2` trong hướng dẫn này là fixture tương thích của thư viện kiểm thử, không phải tuyên bố về bản vá hiện tại của site. Thay đổi phiên bản giữa chiến dịch được báo cáo là kết quả bị chặn của matrix (JSON riêng, exit `2`); wrapper dùng chung vẫn reconcile và cleanup, và report gộp của nó không mang các trường phiên bản, nên không tuyên bố trạng thái bị chặn ở cấp wrapper.
- **Tiếp nhận bản vá core mới:** hãy rà soát ghi chú phát hành upstream trước, rồi chỉ sửa giá trị của site đó trong `tests/Fixtures/lab-core-versions.json` trong một commit nêu tên thông báo đã rà soát, và chạy lại selftest offline (`php tests/E2E/role-seo-stability.php selftest`) cùng các lượt integration lab focused và full ở đợt lease tiếp theo. Giá trị `wp71` hiện tại được đo trên site lab ngày 2026-11-26 (WordPress 7.1.5, bản phát hành bảo mật công bố 2026-11-18) và đo lại ở gate33a ngày 2026-12-12 sau khi site tự cập nhật vượt qua giá trị đó (WordPress 7.2 `Vince`, công bố 2026-12-08, hai lần đọc trực tiếp ổn định); hãy đo lại ở đợt lease tiếp theo trước khi tuyên bố target manifest `7.2` xanh.
- **Tự động cập nhật core trong lab:** cấu hình site lab định nghĩa WP_AUTO_UPDATE_CORE là false, nên site lab giữ nguyên phiên bản core đã có trong volume của nó cho tới khi con người chấp nhận bản vá mới qua quy trình manifest đã rà soát trong hướng dẫn này; cập nhật plugin, theme và translation giữ nguyên. Thay đổi phiên bản quan sát được trên site lab vì thế là thay đổi do con người hoặc image cần điều tra, không bao giờ là cập nhật nền để chấp nhận lặng lẽ.
- **Lệnh (offline, không cần lab):**
  ```bash
  php tests/E2E/role-seo-acceptance.php selftest
  php tests/E2E/role-seo-acceptance.php fingerprint --root .
  ```

---

### 2.9 Bằng chứng End-to-End theo tính năng, ánh xạ Block A/B và hợp đồng cache

- **Quy ước site và lease:** mọi việc trên lab dùng namespace `xnetvn-agent-hub-wp`, đặt `RTL_AGENT` bằng danh tính assignee được giao và chạy `rtl.py` với `--dir "$PWD"` từ worktree đang thuê. Hoàn tất thứ tự single-site `wp69` rồi `wp71` trước mọi lần chuyển single sang network; chạy `network-main` trước `network-child` rồi quay lui về single-site. Kiểm lease thuộc worktree này trước khi chạy và nhả lease sau cùng, sau khi mọi lệnh kéo bằng chứng và kiểm tra dùng lab đã xong; không gọi `rtl.py` sau khi nhả. Với chiến dịch catalog, ghi và truyền commit 40-hex đã kiểm qua `XNETVN_MATRIX_REVISION` và `/work/.local/sync-revision`, truyền cùng commit đó qua `XNETVN_REVISION` cho runner settings/quyền riêng tư và runner vòng đời khóa, sau đó không sửa `matrix.json`, `results.json` hay `catalog-report.json`.
- **Quy tắc kéo JSON từ lab:** báo cáo JSON nằm trên hệ thống tệp của lab (`/work/.local/...`). Kéo chúng khi lease còn giữ bằng `python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir "$PWD" toolbox -- cat <path>` và không đưa credential, hash, giá trị argument hay secret vào báo cáo, log hay artifact.
- **Block A:** chiến dịch ma trận catalog đầy đủ (`infra/remote/run-catalog-role.sh <target> <campaign>` cho `wp69`, `wp71`, `network-main`, `network-child`) với N/A bảo vệ cho purge được phép trên cả bốn target gốc và chứng minh purge thành công chỉ trên bản cài dùng một lần `p11purge_<8hex>_`; nhóm HTTP (`composer test:http -- <site>` / `infra/remote/run-http-matrix.sh <site>`) gồm `N-36`; và chứng minh vòng đời khóa `infra/remote/run-key-lifecycle-e2e.sh <site>` với `tests/E2E/key-lifecycle-e2e.php`. Runner vòng đời khóa bao phủ secret hiện một lần, thu hẹp scope, hết hạn, xoay khóa với thời gian ân hạn và secret mới, thu hồi tức thì, hạ quyền/xóa/nâng quyền chủ khóa, hai lượt xoay đồng thời (`201` và `503 unavailable` kèm đọc lại toàn vẹn hàng), từ chối session khác khóa qua giao thức `2025-11-25`, khôi phục cache fixture, dọn ledger và quét secret chính xác, ghi `/work/.local/key-lifecycle/<site>.json`. Block A còn kiểm tra một key biên tập viên bị đánh cắp làm được gì (`infra/remote/run-stolen-key.sh <target>` cho `wp69`, `wp71`, `network-main`, `network-child` với `tests/E2E/stolen-key-e2e.php`, các ca `SK-01` đến `SK-07`, báo cáo `/work/.local/stolen-key/<target>.json`), mười ca lạm dụng `P12-` của nhóm HTTP, bộ test bài có mật khẩu và trang đặc biệt `tests/Integration/ProtectedContentAccessTest.php`, cùng các test người dùng hiện tại là người khác, nonce hết hạn và từng lớp lọc HTML của thuật ngữ.
- **Block B:** chạy `infra/remote/check-package.sh <archive> <site>` trước, với `XNETVN_PACKAGE_BACKUP_PATH` và `XNETVN_PACKAGE_BACKUP_SHA256` trỏ tới bản sao lưu cơ sở dữ liệu tạo trước lượt chạy, rồi chứng minh settings/quyền riêng tư `infra/remote/run-settings-privacy-e2e.sh <site>` với `tests/E2E/settings-privacy-e2e.php` bao phủ động mọi trường `WpSiteSettings::DEFAULTS` (hiệu ứng runtime hợp lệ, từ chối `400` với kho lưu trữ không đổi và hợp đồng fail-closed khi option hỏng: với từng trường bị hỏng, chỉ route MCP trả `503` kèm `xnetvn_agent_hub_wp_configuration_unavailable`, còn trang chủ, REST index và WP-CLI vẫn hoạt động, không tool nào chạy, không có PHP fatal trong log và settings được khôi phục), trường audit/không rò giá trị argument/lọc, che IP, xuất và xóa dữ liệu cá nhân đã đăng ký, bắt thư thông báo qua MU-plugin `pre_wp_mail` thuộc sở hữu với bật/tắt, lịch và chạy hook cron, và retention/cron hết hạn phá hủy chỉ trong tiền tố dùng một lần `p11audit_<8hex>_` với chặn trước thay đổi khi có ứng viên lạ, và bảo vệ sentinel. Hiệu ứng của `delete_data_on_uninstall` được đọc từ report của `check-package.sh` cho cùng site và commit, không bao giờ từ việc uninstall trên `/sites/...`. Block B còn gồm wrapper cache `infra/remote/run-cached-concurrency.sh <site>` bật `cache-fixture.sh` cho `wp69` và `wp71`, gọi `run-cache-concurrency.sh`, và trong `EXIT` trap tắt cả hai site rồi xác minh `object-cache.php` cùng trạng thái sở hữu đã được gỡ; runner đóng gói/vòng đời mở rộng `infra/remote/check-package.sh <archive> <site>` với multisite `package_ms_<site>_` cô lập và bằng chứng sao lưu; real-client tham số hóa `infra/remote/run-real-clients.sh wp69` và `wp71`; và `infra/remote/run-benchmark.sh` (`wp69` bắt buộc, bằng chứng `wp71` ghi riêng). Báo cáo settings/privacy nằm ở `/work/.local/settings-privacy/<site>.json`. Bài kiểm tra cài đặt có thêm ca `P12-DEFAULT-SERVER` (đối tượng `default_server` trong báo cáo). `infra/remote/run-security-scans.sh` chạy Semgrep, Trivy, `composer audit` và `npm audit` trên mã nguồn đã đồng bộ và ghi vào `/work/.local/security-scans/`; script chỉ báo lỗi khi một công cụ không tạo được báo cáo. Semgrep (LGPL-2.1-or-later) và Trivy (Apache-2.0) được tải vào lab chỉ để chạy, không bao giờ đóng gói.
- **Hợp đồng cache:** wrapper cache là chủ sở hữu ranh giới bật/tắt; bật cả hai site trước khi gọi worker đếm, luôn tắt cả hai trong `EXIT` trap trên mọi đường thoát, xóa drop-in `object-cache.php` thuộc sở hữu và trạng thái counter của cả hai site, và xác nhận khôi phục sạch trước khi báo thành công.
- **Điều kiện của benchmark và client thật:** `infra/remote/run-benchmark.sh <site>` cần object cache lâu bền: chạy `infra/remote/cache-fixture.sh enable <site>` trước và `disable <site>` sau, kể cả khi benchmark hỏng. `run-real-clients.sh` và `run-content-media-client.sh` đọc gói chứng chỉ tin cậy trong `/work/.local/mcp-clients-trust/` (`lab-public-cert.pem` cho `wp69`, `lab-public-cert-wp71.pem` cho `wp71`, quyền `0600`). Gói này chứa hai chứng chỉ công khai: chứng chỉ do `setup-client-tls.sh <site>` tạo trong container của website, và chứng chỉ của cổng HTTPS trên máy lab. Container được tạo lại sẽ mất chứng chỉ thứ nhất, nên phải chạy lại bước cài và cập nhật gói. Không bao giờ sao chép khóa riêng, và không lấy chứng chỉ từ chính máy chủ TLS đang được kiểm thử.
- **Phạm vi của client thật:** `run-real-clients.sh <site>` cho Inspector và FastMCP mỗi bên đọc một tool của mọi nhóm (system, content, taxonomy, media, comments, users) và ghi bằng một tool của mọi nhóm ghi được (content, taxonomy, media, comments). Runner so kết quả với yêu cầu và với số lần tool bắt đầu chạy ở phía máy chủ. Sau khi khóa bị thu hồi, `tools/list` và `tools/call` đều phải thất bại và không tool nào được chạy.
- **Cài đặt proxy tin cậy:** bài kiểm settings gửi yêu cầu HTTP thường từ toolbox tới container của website với giá trị header `HTTPS`. Phần khởi động của lab chỉ nhận giá trị chữ thường, nên câu trả lời (`200`, hoặc `403` kèm `xnetvn_agent_hub_wp_insecure_transport`) chỉ đến từ settings của plugin.
- **Dừng một runner:** runner có bước khôi phục website sẽ chạy driver qua `infra/remote/driver-group.sh`. Khi nhận `INT`, `TERM` hoặc `HUP`, nó dừng driver trước rồi mới khôi phục website. Không dùng `KILL`: khi đó không trap nào chạy, nên website giữ settings kiểm thử và tệp trạng thái riêng còn lại để dọn tay. Khi còn tệp trạng thái này, runner settings và runner key in đường dẫn của nó và từ chối chạy.
- **Report cũ:** mỗi runner xóa report trước đó khi bắt đầu. Report ghi site và commit được kiểm; hãy so commit này trước khi dùng report làm bằng chứng.

## 3. Lệnh Chạy Toàn Diện Trước Khi Cam Kết (Pre-commit Quality Gate)

Để đảm bảo toàn bộ mã nguồn đạt chuẩn 100% trước khi tạo commit hoặc Pull Request:

```bash
# Chạy toàn bộ kiểm tra chất lượng (Lint, Analyse, Unit Test)
composer check
```

Lệnh `composer check` tương đương với việc thực thi tuần tự:

1. `composer lint`: Kiểm tra PSR/WordPress coding standards.
2. `composer lint:bootstrap`: Kiểm tra tính tương thích cú pháp PHP 7.2 cho các file bootstrap.
3. `composer analyse`: Phân tích tĩnh cấp độ cao nhất với PHPStan Level 8.
4. `composer test:unit`: Chạy toàn bộ Unit Tests.
5. `composer check:runner-prefix-guard`: Kiểm tra mọi runner phòng lab từ chối tiền tố bảng không disposable trước PHPUnit (`tests/Tooling/check-runner-prefix-guard.py --self-test`, không cần dịch vụ).

`composer check` còn chạy `composer check:docs`: đối chiếu mặc định cài đặt đã ghi với `WpSiteSettings::DEFAULTS` (`bin/check-settings-docs.py`) và kiểm đối xứng tài liệu Anh/Việt cùng mọi liên kết tài liệu tương đối (`bin/check-docs-parity.py`).

---

## 4. Kiểm Thử Trên Phòng Thí Nghiệm Từ Xa (Remote Test Lab)

Kiểm thử nặng, kiểm thử tải đa luồng, kiểm tra tương thích trình duyệt E2E và ma trận HTTP bảo mật chạy trên server test dùng chung qua skill `lc-udev-remote-test-lab` (`rtl.py`). Không chạy dịch vụ, database hay browser cục bộ cho các bộ này.

### 4.1 Thiết Lập và Preflight

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" preflight
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" plan --compose-file compose.yaml --site wp69:80 --site wp71:80
```

Đọc output plan (RAM trống, đĩa, limits, projects). Preflight hoặc plan bị chặn thì dừng lượt chạy; chẩn đoán bằng `rtl.py diagnose --fetch` và phân biệt lỗi môi trường với bug dự án.

### 4.2 Khởi Động Lab (Hai Site)

```bash
npm run remote:plan
npm run remote:up
```

`npm run remote:plan` kết xuất và lint plan hai site (`wp69:80`, `wp71:80`). `npm run remote:up` đồng bộ, khởi động stack và tạo cả hai site WordPress. Giữ volume test khi stop; không purge hay xóa dữ liệu thật.

### 4.3 Địa Chỉ Kiểm (`UI_BASE_URL` và `--base-url`)

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" handoff --dir "$PWD"
UI_BASE_URL="<địa chỉ HTTPS từ handoff cho một site>"
```

Đặt `UI_BASE_URL` trong shell từ `rtl.py handoff` của namespace site tương ứng. Đây là địa chỉ thử, không phải credential; không commit và không tự chế. Mọi lệnh E2E dưới đây đọc biến đó qua `--base-url "$UI_BASE_URL"`. Chạy các bộ đã chọn lần lượt cho từng site (`wp69`, rồi `wp71`).

Mọi lệnh `rtl.py` cho lab này dùng namespace đã đăng ký `xnetvn-agent-hub-wp`; không truyền `--name` để ghi đè namespace.

### 4.4 Chạy Các Bộ

```bash
# Ma trận HTTP bảo mật
composer test:http

# Bộ UI focused, từng site một
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=tests/E2E/playwright.remote.config.js --grep UI-OV'
```

Thay tag `--grep` bằng bộ ở §2.7 (`UI-FX`, `UI-COM`, `UI-OV`, `UI-TL`, `UI-KY`, `UI-AC`, `UI-ST`, `UI-HP`, `UI-NT`, `UI-A11Y`). Bộ integration và HTTP dùng §2.2 và §2.6. Kiểm UI bao phủ viewport `390px`/`768px`/`1440px` và reflow `320px`, tiếng Anh và RTL, Unicode và tên dài, bàn phím, focus, nhãn, contrast, loading, empty, error, success và ca hết phiên hoặc mất quyền khi áp dụng.

`UI-A11Y` nằm trong tập `ui-*.spec.js`, nên lệnh P13 bên dưới cần fixture giao diện và mu-plugin phải-sang-trái `tests/E2E/ui-a11y-rtl.php`. Các công cụ lab liên quan:

```bash
TOOLBOX=(python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir "$PWD" toolbox --)
"${TOOLBOX[@]}" cp /work/tests/E2E/ui-a11y-rtl.php /sites/wp69/wp-content/mu-plugins/xnetvn-a11y-rtl.php
# ... run the suite with --grep UI-A11Y, then remove the copy:
"${TOOLBOX[@]}" rm /sites/wp69/wp-content/mu-plugins/xnetvn-a11y-rtl.php

# Queries, peak memory and server time with the plugin off and on (only deactivates)
"${TOOLBOX[@]}" env XNETVN_RTL=1 python3 -I /work/tests/E2E/cost-on-off.py wp69

# Temporary translation: build the PO, check it with msgfmt, install, then remove
python3 -I tests/E2E/ui-i18n-po.py languages/xnetvn-agent-hub-wp.pot tests/E2E/zz-vi.po && msgfmt --check -o /dev/null tests/E2E/zz-vi.po
"${TOOLBOX[@]}" bash /work/tests/E2E/ui-i18n-lab.sh wp69 install /work/tests/E2E/zz-vi.po
# Khi đã cài bản dịch, chạy hai ca kiểm thử bản dịch. Thiếu UI_TRANSLATED=1 thì chúng bị bỏ qua; các ca giao diện khác chờ chữ tiếng Anh
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && UI_TRANSLATED=1 npx playwright test tests/E2E/ui-tools.spec.js tests/E2E/ui-settings.spec.js --config=tests/E2E/playwright.remote.config.js --grep "UI-TL-09|UI-ST-12"'
# ... delete tests/E2E/zz-vi.po afterwards; never commit it
"${TOOLBOX[@]}" bash /work/tests/E2E/ui-i18n-lab.sh wp69 remove
```

Trước 2027-01, các project Playwright `firefox` và `webkit` trong `playwright.remote.config.js` không khai báo `browserName` nên thực ra chạy Chromium: các bản ghi "ba trình duyệt" trước đây từ cấu hình này chỉ là bằng chứng cho Chromium.

Bộ nghiệm thu P13 là `tests/E2E/admin.spec.js` cộng mọi file `tests/E2E/ui-*.spec.js`. Chạy không lọc tag, mỗi single-site một lượt:

```bash
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test tests/E2E/admin.spec.js tests/E2E/ui-*.spec.js --config=tests/E2E/playwright.remote.config.js'
```

Trên multisite network, dùng domain canonical `.local` (alias làm mất blog path), thêm `/ui-second/` cho target con, và chỉ chạy nhóm nghiệm thu network:

```bash
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test tests/E2E/ui-acceptance.spec.js --grep "@ui-acc-net" --config=tests/E2E/playwright.remote.config.js'
```

`tests/E2E/seo-review.spec.js` thuộc luồng bài viết S6 được giữ lại, cần handoff S6 và nằm ngoài P13; không thêm nó vào bộ trên.

Ma trận vai trò của catalog chạy theo phase, vì một lệnh `rtl.py exec` bị giới hạn 600 s và một lượt chạy trọn vẹn lâu hơn mức đó. `XNETVN_CATALOG_PHASE` chọn phase; mọi phase của một target dùng chung một campaign:

```bash
TESTED_COMMIT="$(git rev-parse HEAD)"
CATALOG_CAMPAIGN="cat-$(date -u +%Y%m%dT%H%M%SZ)"
for phase in main auth-subscriber-1 auth-subscriber-2 auth-anonymous-1 auth-anonymous-2 finish; do
  RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- env XNETVN_MATRIX_REVISION="$TESTED_COMMIT" XNETVN_CATALOG_PHASE="$phase" bash /work/infra/remote/run-catalog-role.sh wp69 "$CATALOG_CAMPAIGN" || break
done
```

Dừng ở phase đầu tiên bị lỗi. `main` tạo fixture mà các phase sau cần. Mỗi phase trước `finish` chỉ báo exit code ma trận của riêng nó; `finish` gộp các phase, dọn dẹp và đưa ra kết luận trong report và exit code. Khi không có biến này, runner làm tất cả trong một lượt (`all`).

Benchmark (`infra/remote/run-benchmark.sh`) liệt kê 13 tool thật của khóa read mà nó dùng: năm tool system và tám tool content. Không bao giờ so số liệu của nó với các mốc 60 tool trước đây, chẳng hạn `docs/en/reports/M1-60-tools.json`.

#### 4.4.1 Đo tương phản và chuyển động bằng máy (`UI-MANUAL`)

Bộ `tests/E2E/ui-manual-equivalence.spec.js` đo bằng máy những mục mà danh sách manual của UI-04 yêu cầu. Bộ này chỉ đọc: nó không tạo, thu hồi hay sửa khóa nào.

```bash
# Mỗi site một lượt: địa chỉ của wp69 trước, rồi địa chỉ của wp71.
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=tests/E2E/playwright.remote.config.js --grep UI-MANUAL'
```

Bằng chứng của một lượt nằm ở `.local/remote-test/<dấu-thời-gian>/`: `ui-manual-equivalence.json` và một tệp `ui-manual/<biến-thể>--<engine>.json` cho mỗi biến thể và mỗi engine. Ngưỡng của bộ đo là cố định và không bao giờ được hạ để ca đỏ thành xanh:

| Ngưỡng | Giá trị |
|---|---|
| Tương phản của chữ thường (WCAG 2.2 SC 1.4.3) | 4.5:1 |
| Tương phản của chữ lớn | 3:1 |
| Vi phạm axe trong `.xnetvn-agent-hub` (`wcag2a`, `wcag2aa`) | 0 ở mọi biến thể được đo |
| `forced-colors: active` | 0 vi phạm axe và tỉ lệ nhỏ nhất 4.5:1 |
| `prefers-reduced-motion: reduce` | 0 phần tử có animation và 0 phần tử có transition bên trong hub |

Các biến thể gồm viewport tham chiếu, mức zoom 200 % và 400 %, locale Ả Rập kèm `dir="rtl"`, màu quản trị `fresh`, `light` và `midnight`, màu trình duyệt và `forced-colors: active`, và giảm chuyển động. Màu quản trị được mô phỏng bằng stylesheet của bộ chọn ở trang hồ sơ và body class tương ứng; stylesheet của màu quản trị được in sau stylesheet của plugin, nên một quy tắc của plugin phải thắng quy tắc của core thì cần độ đặc hiệu cao hơn quy tắc của core (`.wp-core-ui .button` là 0-2-0). Plugin khai báo màu của chính nó cho các nút của hub và nêu màu của bảng màu hệ thống trong khối `@media (forced-colors: active)`; nó không sửa tệp nào của core và không đặt `forced-color-adjust: none`.

#### 4.4.2 Xóa dữ liệu plugin của một website thử nghiệm

`tests/E2E/reset-plugin-data.php` xóa bảng, tùy chọn, sự kiện hẹn giờ và lựa chọn nhận thông báo của chính plugin trên một website thử nghiệm. Script chạy `uninstall.php` thật, rồi xóa bảng `site_keys` cũ và các bảng của plugin mà bộ integration của cùng website để lại. Script chỉ bắt đầu trên `wp69`, `wp71` và `wpnetwork` của lab, và chỉ khi plugin đang tắt (mã thoát 2). Script báo lỗi với mã thoát 1 khi còn sót dữ liệu plugin, kể cả bản chụp khi cấm hoặc thời điểm đặt lại mật khẩu mà uninstall giữ lại trên tài khoản, hoặc khi một bài viết, tệp media, bình luận, tài khoản hay bảng plugin của website khác bị thay đổi.

Trước tiên hãy sao lưu cơ sở dữ liệu dùng chung và kiểm tra rằng bản sao lưu khôi phục được. Sau đó chạy cho từng website:

```bash
bash /work/infra/remote/run-wp.sh wp69 plugin deactivate xnetvn-agent-hub-wp
bash /work/infra/remote/run-wp.sh wp69 eval-file /work/tests/E2E/reset-plugin-data.php --use-include
bash /work/infra/remote/run-wp.sh wp69 plugin activate xnetvn-agent-hub-wp
```

Các lệnh này chạy trong toolbox qua `rtl.py exec toolbox -- bash -c '…'`. Không chạy `rtl.py up` giữa chừng, vì lệnh đó bật lại plugin.

### 4.5 Chạy Chiến Dịch Nghiệm Thu MCP

Chiến dịch chạy hai phase tuần tự của cùng namespace: `single` trước, rồi chuyển chế độ single sang network theo runbook nền đã duyệt, rồi `network`, rồi quay lui về `single` theo runbook. Runner không tự khởi động, dừng hay chuyển đổi stack, và hai phase không bao giờ chạy liền nhau.

```bash
set -o pipefail
ROLE_SEO_CAMPAIGN="role-seo-$(date -u +%Y%m%dT%H%M%SZ)"
php tests/E2E/role-seo-acceptance.php prepare --campaign "$ROLE_SEO_CAMPAIGN" --report-dir ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN"
composer check
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" preflight
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" sync --compose-file compose.yaml --dry-run
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --compose-file compose.yaml toolbox -- bash /work/infra/remote/run-role-seo-acceptance.sh single "$ROLE_SEO_CAMPAIGN" | tee ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN/single.log"
# Chuyển chế độ single sang network theo runbook nền; phase dưới cần stack network đang active.
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --compose-file compose.ui-network.yaml toolbox -- bash /work/infra/remote/run-role-seo-acceptance.sh network "$ROLE_SEO_CAMPAIGN" | tee ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN/network.log"
php tests/E2E/role-seo-acceptance.php verify --campaign "$ROLE_SEO_CAMPAIGN" --report-dir ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN"
```

`prepare` tạo report root với quyền `0700` sau khi kiểm không thành phần đường dẫn nào là symlink hay thuộc sở hữu người khác, và từ chối một chiến dịch còn dữ liệu. Mỗi phase in đúng một khối JSON giữa `ROLE_SEO_REPORT_BEGIN` và `ROLE_SEO_REPORT_END`; verifier đọc hai marker đó, so tập ca quan sát với manifest kỳ vọng và từ chối khối bị thiếu hoặc bị lặp, JSON hỏng, ca thiếu, ca lạ, ca trùng, fingerprint khác manifest, cờ cleanup sai và artifact có nội dung giống credential.

Fingerprint mã là SHA-256 trên danh sách đường dẫn tương đối đã sắp xếp và bytes của `src/`, tệp văn bản trong `tests/`, `infra/remote/`, `composer.lock`, `xnetvn-agent-hub-wp.php` và `uninstall.php`. Cùng mã đó tính nó trên máy nhận và trên bản sync của lab, nên hai phase phải mang cùng một fingerprint; đổi mã giữa hai phase làm phase trước mất hiệu lực.

Private state của chiến dịch (report gốc của nhóm và ledger của fixture) nằm lại trên lab. Chỉ khối phase đã mask mới đi về máy nhận, và verifier quét thư mục report trước khi bàn giao.

Giới hạn của **một** lệnh `rtl.py exec` là 600 s, nên một phase dài hơn (ví dụ phase `single` có nhóm `stability` 5 vòng trên hai site) phải chạy nền **trong** container toolbox và lấy nguyên văn report do phase tự sinh: khởi động `nohup … "$ROLE_SEO_CAMPAIGN" > <report-dir>/<phase>.console.log 2>&1 &`, chờ khối `ROLE_SEO_REPORT_END`, rồi ghi nguyên văn khối đó vào `<phase>.log` cho `verify`. Chạy ma trận network bằng runner thô cần thêm domain canonical vào `/etc/hosts` của container toolbox (acceptance runner tự làm việc này ở `ensure_canonical_dns`). Không tăng giới hạn 600 s, không chạy song song hai lượt và không đổi thứ tự `single` trước `network`.

---

## 5. Mục Tiêu Đối Chiếu Kết Quả Quan Sát (Hồ Sơ Nghiệm Thu)

`git diff --check` chỉ chứng minh whitespace; không bao giờ chứng minh runtime, hosted CI, real-client, host hay sẵn sàng production. Nghiệm thu toàn diện P13 đã chạy ngày 2026-11-04: 198/198 trên `wp69` và `wp71`, 6/6 trên network main và child, Chromium/Firefox/WebKit, không bỏ qua ca nào. Evidence: `.local/remote-test/20261104T102449Z` (`wp69`), `.local/remote-test/20261104T103736Z` (`wp71`), `.local/remote-test/20261104T105310Z` (network main), `.local/remote-test/20261104T105421Z` (network child). Bằng chứng này được ghi trên artifact đóng băng ngày 2026-11-04 trước các commit sau audit; revision hiện tại cần chạy lại P13. Đính chính: cấu hình đó chạy mọi project bằng Chromium, nên bản ghi này chỉ là bằng chứng cho Chromium (xem §4.4).

| Claim | Mục tiêu | Kết quả quan sát trong revision này |
|---|---|---|
| Cổng chất lượng PHP | `composer check` thoát 0 | Kết quả theo từng lượt chạy; ghi lệnh, revision và môi trường. |
| Integration (`XNETVN_TEST_MULTISITE=0/1`), network, ma trận HTTP | Xanh trên cả hai site | Kết quả theo từng lượt chạy; xem hồ sơ chạy. |
| Bộ UI `UI-FX/COM/OV/TL/KY/AC/ST/HP/NT` | Xanh từng bộ trên `wp69` và `wp71` | Kết quả theo từng lượt chạy; focused không thay nghiệm thu đầy đủ. |
| Chiến dịch nghiệm thu MCP theo vai trò và SEO (§2.8, §4.5) | Manifest kỳ vọng bằng tập ca quan sát trên `wp69`, `wp71`, `network-main` và `network-child`; không thiếu, không lạ, không trùng; `fail=0`, `skip=0`; cleanup thuộc sở hữu đã xác minh | Kết quả theo từng lượt chạy; report của chiến dịch và output của verifier là bằng chứng. |
| Metric của chiến dịch MCP (§2.8) | p50, p95, số mẫu, delta bộ nhớ và số vòng là số thật | Kết quả theo từng lượt chạy; metric chưa đo được giữ là `unavailable` và không bao giờ thành 0. |
| TLS được tin cậy, real-client MCP (Claude, ChatGPT và khác), hosted CI, host và production | Có evidence riêng | Chưa xác minh trong revision này; ngoại lệ chứng thư tự ký chỉ áp cho client của lab. |
| Kiểm axe tự động | 0 lỗi axe trên UI thay đổi | Chỉ là tín hiệu; không đọc thành tuân thủ WCAG. |
| Tuân thủ WCAG 2.2 AA | Tuân thủ theo [Tiêu Chuẩn UI/UX](standards/ui-ux-standards.md) | Chưa xác lập; kiểm thủ công WCAG, bàn phím và trình đọc màn hình vẫn thuộc phần nghiệm thu riêng. |
| Nghiệm thu P13 | Ba browser, hai site, multisite xanh | Đã có bằng chứng ngày 2026-11-04 trên artifact trước audit; revision hiện tại đang chờ chạy lại. |
| Thủ công, trình đọc màn hình, real-client, hosted CI, host, production | Có evidence riêng | Chưa xác minh trong revision này. |

Mỗi lượt chạy ghi thời điểm, revision, site (`wp69`/`wp71`), browser, role, lệnh và nguồn `UI_BASE_URL` (`rtl.py handoff`); không ghi credential, hash hay giá trị argument vào log và artifact.
