<!--
  Copyright (c) 2026 xNetVN Inc.
  Website: https://xnetvn.com/
  License: Apache License 2.0 (https://www.apache.org/licenses/LICENSE-2.0)
  Contact: license@xnetvn.net
-->

# ADR-0023: Công cụ build và hợp đồng phụ thuộc cho giao diện quản trị React

- Trạng thái: Đã chấp thuận (2026-12-26). P07 đã ghi lại quyết định và bằng
  chứng đo được; P08 chuyển ADR này vào `docs/en/adr/`, áp dụng thay đổi phụ
  thuộc, build, đóng gói và CI, đồng thời thay các màn hình Overview, Tools và
  Help bằng vỏ React. Bản tiếng Anh
  (`docs/en/adr/0023-react-admin.md`) là nguồn chuẩn.
- Liên quan: bước 5 của kế hoạch đã duyệt (P07/P08/P09), FR P08 (vỏ quản trị
  mới), FR P09 (Keys, khóa hồ sơ, Activity, Settings), ADR-0019 (chính sách độ
  bao phủ), ADR-0022 (không mở kết nối ra ngoài; cấu trúc ADR mẫu).

## Bối cảnh

Các màn hình quản trị sẽ chuyển sang thành phần React do WordPress cung cấp
(components, element, api-fetch, i18n, a11y, notices). Bước 5 của kế hoạch yêu
cầu một công cụ build JavaScript có cây phụ thuộc không có cảnh báo audit và
một bản build ghi tệp phụ thuộc WordPress cạnh mỗi điểm vào. P07 phải thử
`@wordpress/scripts` trước cùng `npm audit fix` và các `overrides` hiện có
trong `package.json`; nếu audit không sạch thì phải dùng esbuild (MIT) và định
nghĩa danh sách externals, tệp phụ thuộc và cách trích chuỗi dịch. P07 không
thay đổi mã giao diện, kiểm thử hay tài nguyên phát hành.

Kế hoạch và phiếu ghi số liệu ngày 2026-12-24 cho `@wordpress/scripts` 38.0.1
(1.197 gói, 15 cảnh báo, 2 high). Không có log nào trong kho tạo ra các số đó.
P07 đo lại trong thư mục tạm ngoài kho và ghi số thực tế bên dưới.

## Quyết định

1. **Công cụ build: esbuild 0.28.2, giấy phép MIT.** Lần thử
   `@wordpress/scripts` không sạch (xem Bằng chứng), nên phương án dự phòng của
   phiếu được áp dụng. esbuild được gọi từ script nhỏ do kho sở hữu
   `bin/build-admin.mjs` (P08 thêm) qua JavaScript API của esbuild với một
   plugin trích phụ thuộc. Không thêm plugin esbuild WordPress bên thứ ba;
   công cụ, phiên bản và giấy phép được ghi trong ADR này.
2. **Script gói.** `package.json` thêm hai script dùng cho P08 và P09:
   - `"build:admin": "node bin/build-admin.mjs"`
   - `"test:js": "jest"`
   `test:js` là trình chạy kiểm thử JavaScript được chọn, Jest 30.5.2 (MIT).
3. **Phiên bản phụ thuộc phát triển chính xác** (chỉ dùng lúc phát triển;
   không gì vào ZIP WordPress, `.distignore` loại trừ `node_modules`,
   `package*.json`, `build` và `dist`):
   - `esbuild` **0.28.2** (MIT) — công cụ build được chọn.
   - Gói runtime WordPress cung cấp, cài qua thẻ npm `wp-6.9`:
     `@wordpress/a11y` **4.33.1**, `@wordpress/api-fetch` **7.33.1**,
     `@wordpress/components` **30.6.5**, `@wordpress/element` **6.33.1**,
     `@wordpress/i18n` **6.6.1**, `@wordpress/notices` **5.33.1**
     (GPL-2.0-or-later, phụ thuộc chỉ dùng lúc phát triển của build/kiểm thử).
   - Ghim peer mà các gói đó yêu cầu: `react` **18.3.1** và `react-dom`
     **18.3.1** (MIT). Chúng thỏa peer `^18` của `@wordpress/components`
     30.6.5 và `@wordpress/notices` 5.33.1; React không bao giờ được import
     trực tiếp và không bao giờ bị đóng gói (FR P08 ngoài phạm vi).
   - Bộ Jest (trình chạy kiểm thử được chọn): `jest` **30.5.2**,
     `jest-environment-jsdom` **30.5.2**, `babel-jest` **30.5.2** (MIT);
     `@wordpress/jest-preset-default` **14.2.0** và
     `@wordpress/babel-preset-default` **10.4.1** (GPL-2.0-or-later, chỉ dùng
     lúc phát triển); `@babel/core` **7.29.21** (MIT).
   - Các `overrides` hiện có giữ nguyên. Hai override được thêm cho cây mới và
     ghi tại đây: `uuid` **11.1.1** (sửa GHSA-w5hq-g745-h8pq qua
     `@wordpress/components` 30.6.5 khai báo `uuid ^9.0.1`) và `parse5`
     **8.1.1** (sửa GHSA-wp8c-jm64-5g84 qua `jest-environment-jsdom` 30.5.2 /
     `jsdom` 26.1.0). Cả hai override chỉ dùng lúc phát triển; tuyên bố audit
     sạch được đo trên cây đã cài bằng `npm audit` thường, không phải
     `--package-lock-only`.
4. **Danh sách externals.** Mỗi import `@wordpress/*` được ánh xạ tới một
   handle script và global của WordPress; plugin build phân giải specifier
   thành một module nhỏ `module.exports = window.wp.<global>`, nên bundle không
   chứa bản sao thư viện WordPress nào. Import `@wordpress/*` không có trong
   ánh xạ và import trực tiếp `react` hoặc `react-dom` làm build thất bại.

   | Specifier import | Handle script | Global |
   |---|---|---|
   | `@wordpress/a11y` | `wp-a11y` | `window.wp.a11y` |
   | `@wordpress/api-fetch` | `wp-api-fetch` | `window.wp.apiFetch` |
   | `@wordpress/components` | `wp-components` | `window.wp.components` |
   | `@wordpress/element` | `wp-element` | `window.wp.element` |
   | `@wordpress/i18n` | `wp-i18n` | `window.wp.i18n` |
   | `@wordpress/notices` | `wp-notices` | `window.wp.notices` |

   `react` và `react-dom` không nằm trong bảng externals và không bao giờ được
   import trực tiếp. Lõi WordPress đăng ký các handle `react` (18.3.1.1),
   `react-dom` và `react-jsx-runtime` với bản dựng UMD đặt `window.React` và
   `window.ReactDOM` (WP 7.2 `wp-includes/script-loader.php:84-86,102-104`;
   WP 6.9 `wp-includes/script-loader.php:91-93,109-111`;
   `wp-includes/js/dist/vendor/react.js:13` và `react-dom.js:13`), và
   `@wordpress/element` phụ thuộc các handle `react`, `react-dom` và
   `wp-escape-html`. Plugin không liệt kê `react`/`react-dom` trong bảng
   externals và không phụ thuộc các global đó: `@wordpress/element`
   (`wp-element`) là thể hiện React duy nhất, và guard của build từ chối
   import trực tiếp `react`, `react-dom` hay `@wordpress/*` không có ánh xạ.
5. **Mẫu tệp phụ thuộc và stylesheet.** Mỗi điểm vào ghi một tệp PHP cạnh
   bundle: `assets/admin/<entry>.asset.php` (ví dụ
   `assets/admin/index.asset.php`). Mỗi tệp trả về:

   ```php
   <?php
   return array(
       'dependencies' => array( 'wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n', 'wp-notices' ),
       'version' => '<12-hex content hash of the emitted .js and .css files>',
   );
   ```

   `dependencies` là danh sách sắp xếp của sáu handle trong bảng externals;
   giữ đủ sáu giúp mọi bản build có cùng hợp đồng phụ thuộc WordPress và handle
   không dùng không gây hại. `version` là hash nội dung của script và
   stylesheet đã build. `bin/build-admin.mjs` cũng sao chép
   `resources/admin/index.css` sang `assets/admin/index.css` từng byte, nên
   stylesheet đã build giữ tính tất định và selector vẫn nằm trong `.xnetvn-*`.
   Các tệp bundle, tệp `.asset.php` và stylesheet đã sao chép dưới
   `assets/admin/` được commit; P08 đăng ký `index.js` và `index.css` đã build
   với phụ thuộc và phiên bản từ `index.asset.php` trên các màn hình vỏ React,
   và kiểm thử tích hợp đọc mọi `assets/admin/*.asset.php` rồi khẳng định mọi
   handle liệt kê đều được đăng ký. P08 cũng kiểm tra rằng build lại tạo đúng
   đầu ra đã commit trong job CI `tooling`.
6. **Trích chuỗi dịch.** Giữ `wp i18n make-pot` của WP-CLI (đã dùng trong
   `bin/make-pot.sh`) làm bộ trích duy nhất. Nó quét PHP và JavaScript (`__`,
   `_x`, `_n`, `sprintf` translator comments) và luôn bỏ qua `*.min.js`. Trong
   P08 danh sách loại trừ chỉ thêm `resources/admin/**/*.test.js`;
   `resources/admin` và `assets` vẫn được quét cho đến khi P09 xóa script và
   stylesheet quản trị cũ. Sau P09 danh sách loại trừ bỏ qua cả
   `resources/admin/**/*.test.js` và thư mục sinh `assets`, nên mọi chuỗi
   quản trị đang dùng được trích từ nguồn `resources/admin/` và bundle đã
   build không bị quét hai lần. Lệnh ví dụ (chạy trong spike, POT tạo với 4
   chuỗi):

   Sửa đổi 2027-01-01: `assets` được quét trở lại. WordPress tìm tệp dịch
   script theo đường dẫn của bundle được nạp, nên POT thiếu tham chiếu
   `assets/admin/index.js` làm mọi màn hình quản trị không được dịch. Mỗi
   chuỗi giờ tham chiếu cả nguồn và bundle, và
   `tests/Unit/Tooling/ScriptTranslationReferencesTest.php` sẽ thất bại nếu
   thiếu. Lệnh dưới đây là lệnh gốc của spike, giữ làm hồ sơ; lệnh hiện hành
   nằm trong `bin/make-pot.sh`.

   ```bash
   wp i18n make-pot . languages/xnetvn-agent-hub-wp.pot \
     --slug=xnetvn-agent-hub-wp --domain=xnetvn-agent-hub-wp \
     --exclude=vendor,node_modules,assets,tests,bin,.local,docs,resources/admin/**/*.test.js
   ```

   Tệp đã build không được dùng tên `.min.js`, vì công cụ trích bỏ qua chúng.
7. **Lý do.** `@wordpress/scripts` 38.0.1 là GPL-2.0-or-later và sau
   `npm install --ignore-scripts`, `npm audit fix --ignore-scripts` cùng các
   `overrides` hiện có vẫn báo 17 cảnh báo (3 low, 8 moderate, 6 high) trên
   cây đã cài; sửa cần `--force`/đổi phiên bản phá vỡ và thu hẹp phạm vi hay
   hạ ngưỡng audit là ngoài phạm vi. esbuild (MIT) cho bundle, externals và
   tệp phụ thuộc cần thiết với cây chỉ phát triển nhỏ mà cây đã cài báo
   `found 0 vulnerabilities` theo `npm audit` thường và
   `npm audit --package-lock-only`. Máy đo: Node v24.18.0, npm 12.2.3.

## Bằng chứng (P07, thư mục tạm ngoài kho)

Thư mục spike `/tmp/opencode/p07-spike/` (không commit); bản sao bằng chứng
dưới
`/home/udev/xdev/projects/githubcom/wordpress/xnetvn-agent-hub-wp/.local/docs/reports/audit/2026/12/2026-12-24_14-00_wporg-remediation/p07-logs/`.

### Lần thử 1 — `@wordpress/scripts` 38.0.1 (GPL-2.0-or-later), bị từ chối

- Cài trong `/tmp/opencode/p07-spike/spike` từ bản sao `package.json` và
  `package-lock.json` gốc với install script tắt
  (`npm install --ignore-scripts`), kèm `@wordpress/scripts` 38.0.1 và sáu gói
  `@wordpress/*` của `wp-6.9`, ghim `react`/`react-dom` 18.3.1 và bộ Jest;
  `overrides` hiện có giữ nguyên.
- Số gói: `added 1699 packages` (`npm ls --all` mã thoát 0; 1.700 mục
  `npm ls --all --parseable` tính cả gốc; 967 thư mục `node_modules` cấp đầu;
  lockfile 1.730 mục `node_modules/`).
- `npm audit fix --ignore-scripts` mã thoát 1; `npm audit` thường sau đó:
  **17 lỗ hổng (3 low, 8 moderate, 6 high)**; `npm audit` mã thoát 1. Sửa cần
  `npm audit fix --force` và hạ/nâng các gói đã ghim (ví dụ
  `@wordpress/scripts@35.0.0`, `@wordpress/components@45.2.1`,
  `jest-environment-jsdom@30.4.1`), không được phép và không sạch. Log:
  `p07-logs/scripts-attempt/`.
- Phát hiện thêm: trong `@wordpress/scripts` 38.x script `test-unit-js` chạy
  Vitest 5 chứ không phải Jest; đường Jest là `wp-scripts test-unit-jest`,
  một adapter bảo trì, nên P08 sẽ thừa hưởng bộ công cụ đang chuyển khỏi trình
  chạy Jest mà phiếu đã chọn.

### Lần thử 2 — esbuild 0.28.2 (MIT), được chọn

- Thư mục `/tmp/opencode/p07-spike/spike-esbuild`; bản sao `package.json` và
  `package-lock.json` gốc; install script tắt; ghim đúng như Quyết định 3;
  `overrides` hiện có thêm `uuid` 11.1.1 và `parse5` 8.1.1.
- `npm install --ignore-scripts --no-audit --no-fund`: `added 864 packages in
  26s`; audit ngay sau: `found 0 vulnerabilities`.
- Kiểm tra AC-001 chính xác chạy sau `rm -rf node_modules assets` trong thư
  mục đó:

  ```text
  npm ci --ignore-scripts && npm ls --all && npm run build:admin && test -n "$(ls assets/admin)" && npm audit
  ```

  Kết quả: mã thoát 0; `npm ls --all` mã thoát 0; `npm ci --ignore-scripts`
  báo `added 864 packages, and audited 865 packages`; `npm run build:admin`
  ghi `assets/admin/index.js` và `assets/admin/index.asset.php` (`assets/admin`
  không rỗng); `npm audit` thường in `found 0 vulnerabilities`.
  `npm audit --package-lock-only` cũng thoát 0 với
  `found 0 vulnerabilities`. Log: `p07-logs/esbuild-spike/esbuild-ac001.log`,
  `esbuild-install.log`, `esbuild-audit-1.log`, `esbuild-audit-lock-only.log`.
- `npm run test:js -- --runInBand`: `Test Suites: 1 passed, 1 total; Tests: 1
  passed, 1 total` (Jest, không phải Vitest). Log:
  `p07-logs/esbuild-spike/esbuild-test-js-1.log`.
- Tệp phụ thuộc tạo ra `assets/admin/index.asset.php` trả về
  `dependencies => ['wp-a11y', 'wp-api-fetch', 'wp-components',
  'wp-element', 'wp-i18n', 'wp-notices']` và `version =>
  'e1b1c00d732f'`; bundle không chứa React hay thư viện WordPress.
- Handle được kiểm tra trên WordPress 6.9 (lab `wp69`, namespace
  `xnetvn-agent-hub-wp`): `wp-a11y OK`, `wp-api-fetch OK`, `wp-components
  OK`, `wp-element OK`, `wp-i18n OK`, `wp-notices OK` (log
  `p07-logs/ac002-wp69-handles.log`).
- Handle được kiểm tra trên `wordpress-7.2.zip` chính thức tải từ
  wordpress.org (`md5 5207d4ff716330a6edff7225007a19ae`, WordPress `7.2`):
  vòng lặp AC-002 thoát 0 không có dòng `MISSING`; cả sáu handle có trong
  `wordpress/wp-includes/assets/script-loader-packages.php` (`a11y.js`,
  `api-fetch.js`, `components.js`, `element.js`, `i18n.js`, `notices.js`).
  Log `p07-logs/ac002-wp72-handles.log` (rỗng = không thiếu) và
  `p07-logs/ac002-wp72-summary.log`; `wp71` (7.1.2) không thay thế được.
- Chuỗi dịch: `wp i18n make-pot` tạo POT với bốn chuỗi spike từ
  `resources/admin/index.js` (log `p07-logs/esbuild-spike/make-pot.log`,
  `spike.pot`).
- Node v24.18.0, npm 12.2.3; nguồn spike và script build được sao sang
  `p07-logs/esbuild-spike/` để người làm P08 chép, không phát hành.

### Triển khai P08 (2026-12-26)

- `bin/build-admin.mjs` giữ bảng externals sáu mục, từ chối import trực tiếp
  `react`/`react-dom` và `@wordpress/*` không có ánh xạ, tạo
  `assets/admin/index.js` và `assets/admin/index.asset.php` (sáu handle sắp
  xếp cùng hash của script và stylesheet) và sao chép
  `resources/admin/index.css` sang `assets/admin/index.css`.
- Vỏ React, các màn hình Overview, Tools và Help nằm trong `resources/admin/`
  và được đăng ký với handle `xnetvn-agent-hub-wp-admin-app`. Keys, Activity,
  Settings và các màn hình hồ sơ giữ cặp script và stylesheet quản trị đọc
  được trước đó (không còn tệp `.min`) cho đến khi P09 thay chúng.
- Cặp tài nguyên quản trị thu nhỏ trước đây và script phụ trợ của nó bị xóa.
  Đóng gói chép `resources` qua `.distignore` (bỏ tệp kiểm thử) và
  `bin/verify-zip.sh` yêu cầu `resources/admin` và `assets/admin`; job CI
  `tooling` build lại bundle và thất bại nếu `assets/admin` có khác biệt.
- `GET /status` thêm `enabled`, `has_eligible_account`, `active_key_count` và
  `has_used_key`. Cách diễn đạt của phiếu "delegation eligibility của người
  dùng hiện tại" không thể đúng với bất kỳ người gọi `/status` nào vì mọi
  người gọi đều giữ quyền quản trị site, mà `DelegationEligibility` luôn từ
  chối như tài khoản bảo vệ; do đó `has_eligible_account` được tính là "ít nhất
  một tài khoản ứng viên có giới hạn trên site này qua
  `DelegationEligibility::check()`", để danh sách kiểm Overview hiện mục đó
  mở và hoàn tất từ trạng thái thật. Cửa sổ ứng viên là 100 ID tài khoản đầu
  tiên theo thứ tự tăng dần (hoặc tối đa 100 mỗi vai trò khi cấu hình danh
  sách ghi đè), nên trên site có hơn 100 ứng viên, một tài khoản đủ điều kiện
  ngoài cửa sổ có thể khiến trường này là false; trường này chỉ là gợi ý trạng
  thái, không phải kiểm toán tài khoản đầy đủ.

### Triển khai P09 (2026-12-26)

- Keys, mục khóa hồ sơ, Activity và Settings chuyển vào cùng ứng dụng React
  trong `resources/admin/` (FR_v1.0_2026-12-24_02). Mục hồ sơ gắn riêng
  component Keys trần, không có shell quản trị và không gọi `/status`; các
  giao diện khác kết xuất trong `Shell`.
- Dialog khóa một lần dùng Modal của `@wordpress/components` với
  `shouldCloseOnClickOutside=false`, `shouldCloseOnEsc=false` và
  `isDismissible=false`; chỉ nút "I have saved the key" mới đóng, còn khi
  đóng, `pagehide` hoặc request lỗi sẽ xóa khóa và mật khẩu khỏi state và
  trang. Response tạo hoặc xoay vòng bị mất không bao giờ gửi lại và hiện
  đúng câu kết quả chưa xác định.
- Settings kết xuất các thẻ nhóm cho 24 cài đặt đã lưu bằng điều khiển native
  có nhãn và lưu qua `PUT /settings` kèm cookie nonce; không còn dùng
  `options.php`. `PUT /settings` trả 400 với `data.params` theo tên cài đặt
  và không bao giờ chứa giá trị đã gửi, dựa trên
  `SettingsValidationException` và được kiểm cho cả sáu cài đặt dạng danh
  sách ở cả lớp schema lẫn service. Thay đổi chưa lưu sẽ cảnh báo trước khi
  rời trang.
- Script và stylesheet quản trị cũ bị xóa; cặp tệp thu nhỏ cũ và script phụ
  trợ đã bị xóa trước đó. `bin/verify-zip.sh` và fixture đóng gói yêu cầu các
  tệp đã build dưới `assets/admin/`, và `bin/make-pot.sh` loại trừ thư mục
  sinh `assets` trong khi `resources/admin/` vẫn được quét. (Đã thay thế ngày 2027-01-01: xem quyết định 6.)

## Hệ quả

- P08 và P09 thêm ghim, hai override, script `build:admin`/`test:js` và
  `bin/build-admin.mjs`; P09 xóa script và stylesheet quản trị cũ và thêm
  loại trừ `assets` vào `bin/make-pot.sh` sau khi các màn hình chuyển xong. (Đã thay thế ngày 2027-01-01: xem quyết định 6.)
- Bundle quản trị không bao giờ đóng gói React hay thư viện WordPress đã cung
  cấp; mỗi import gói WordPress ánh xạ một handle `wp-*` liệt kê trong
  `assets/admin/<entry>.asset.php`.
- CI audit (`.github/workflows/dependency-audit.yml`) giữ
  `npm audit --package-lock-only` thường, không đổi phạm vi hay ngưỡng;
  `npm audit` thường trên cây đã cài phải giữ 0 lỗ hổng.
- Phụ thuộc chỉ phát triển không vào ZIP WordPress; đầu ra build, tệp phụ
  thuộc và stylesheet sao chép dưới `assets/admin/` có trong ZIP và được CI
  build lại, kiểm tra.
- Chuyển sang Vitest hoặc `@wordpress/scripts` mới hơn là quyết định riêng và
  cần một lần đo audit sạch mới.

## Hoàn tác

Công việc P07 không thay đổi kho; spike và bằng chứng của nó nằm ngoài kho.
Thay đổi kho của P08 nằm trên nhánh tính năng và hoàn tác bằng revert nhánh
đó: script build, ghim, lockfile, đầu ra build đã chép, sửa đóng gói/CI và các
màn hình React đi cùng nhau, còn các tệp thu nhỏ và script phụ trợ đã xóa
quay lại theo revert. Không có dữ liệu lưu trữ nào thay đổi.
