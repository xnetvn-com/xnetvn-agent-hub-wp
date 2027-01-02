# Tiêu Chuẩn Giao Diện Người Dùng & Trải Nghiệm (UI/UX Standards)

> **Bộ tiêu chuẩn thiết kế giao diện trang quản trị WordPress, hướng tới tính thẩm mỹ, nhất quán và WCAG 2.2 Level AA. Mục tiêu và kết quả quan sát được ghi tách riêng ở §9; xem thêm [Hướng Dẫn Kiểm Thử](../TESTING.md).**

---

## 1. Nguyên Tắc Thiết Kế Giao Diện WordPress Admin

1. **Hòa nhập hoàn hảo với WordPress Core Design System:**
   - Sử dụng các lớp CSS chuẩn của WordPress (`wrap`, `button`, `button-primary`, `notice`, `form-table`, v.v.).
   - Tôn trọng màu sắc giao diện quản trị mà người dùng đã chọn trong Hồ sơ WordPress cá nhân.
2. **Minh bạch & An toàn Tuyệt Đối trong Xử Lý Khóa Bí Mật:**
   - Khóa API bí mật được hiển thị trong hộp thoại nổi (Modal Dialog) với cảnh báo rõ ràng.
   - Hộp thoại có nút sao chép nhanh sử dụng Clipboard API an toàn.
   - Chỉ nút **I have saved the key** đóng dialog khóa; `Escape` và bấm ra ngoài không đóng. Khi đóng, rời trang hoặc gặp lỗi, khóa và mật khẩu hiện tại bị xóa khỏi state và trang.
3. **Phản Hồi Trạng Thái Rõ Ràng (Clear Status Feedback):**
   - Mọi thao tác tạo, sửa, xóa hoặc luân chuyển khóa đều có thông báo trạng thái tức thì (Toast hoặc Admin Notice).
   - Sử dụng trạng thái tải (Loading state / Spinner) khi đang gửi yêu cầu qua API để tránh bấm nhiều lần (Debounce / Disable button).

---

## 2. Tiêu Chuẩn Tiếp Cận WCAG 2.2 Level AA (Accessibility Standards)

Mục tiêu: giao diện quản trị của xNetVN Agent Hub WP hướng tới tiêu chuẩn quốc tế **WCAG 2.2 Level AA**. Mức tuân thủ quan sát được ghi riêng ở §9. Kết quả axe tự động không đủ để kết luận tuân thủ WCAG; xem [Hướng Dẫn Kiểm Thử](../TESTING.md) và [architecture/overview.md](../architecture/overview.md).

### 2.1 Độ Tương Phản Màu Sắc (Color Contrast)

- Văn bản thông thường đạt tỷ lệ tương phản tối thiểu **4.5:1** so với màu nền.
- Văn bản lớn (từ 18pt trở lên) và các biểu tượng giao diện đạt tỷ lệ tối thiểu **3.0:1**.
- Không sử dụng màu sắc làm chỉ số duy nhất để truyền tải thông tin (ví dụ: trạng thái Hoạt động/Đã thu hồi phải có cả nhãn chữ và màu sắc).

### 2.2 Điều Hướng Bằng Bàn Phím (Keyboard Navigation)

- 100% các thành phần tương tác (nút bấm, liên kết, ô nhập liệu, modal) đều có thể truy cập và thao tác hoàn toàn bằng bàn phím (`Tab`, `Shift+Tab`, `Enter`, `Space`, `Esc`).
- Hộp thoại Modal phải có tính năng bẫy tiêu điểm (Focus Trap) khi đang mở và khôi phục tiêu điểm (Focus Restoration) về nút kích hoạt ban đầu sau khi đóng.
- Có chỉ báo tiêu điểm rõ ràng (Visible Focus Ring: `outline: 2px solid #135e96`).

### 2.3 Nhãn Ngữ Nghĩa Cho Trình Đọc Màn Hình (Screen Readers & ARIA)

- Các biểu tượng hoặc nút chỉ có icon phải có thuộc tính `aria-label` mô tả rõ ràng hành động (ví dụ: `aria-label="Sao chép khóa API vào bộ nhớ tạm"`).
- Các thông báo lỗi và trạng thái sử dụng `role="alert"` hoặc `aria-live="polite"` để trình đọc màn hình thông báo cho người khiếm thị mà không làm gián đoạn trải nghiệm.
- Bảng danh sách khóa và nhật ký kiểm toán có tiêu đề cột (`<th>` với `scope="col"`) và chú thích bảng (`<caption>`).

---

## 3. Kiểm Thử Tự Động Giao Diện & Tiếp Cận

- Dự án tích hợp công cụ kiểm tra tự động **`@axe-core/playwright`** trong bộ kiểm thử E2E (`tests/E2E/admin.spec.js`).
- Mục tiêu cho mọi Pull Request làm thay đổi giao diện: kiểm thử Axe Core với **0 lỗi vi phạm WCAG 2.2 AA**. Kết quả axe đạt chỉ là tín hiệu, không tự nó chứng minh tuân thủ WCAG; vẫn cần kiểm thủ công, kiểm trình đọc màn hình và hồ sơ nghiệm thu ở §9.
- Các bộ UI chạy trên Remote Test Lab; xem [Hướng Dẫn Kiểm Thử](../TESTING.md) về thiết lập, `UI_BASE_URL` từ handoff của lab và ánh xạ `UI-FX/COM/OV/TL/KY/AC/ST/HP/NT`.

---

## 4. Các Trang Quản Trị (Sáu Giao Diện)

Vỏ React trong `resources/admin/` kết xuất cả sáu giao diện với một tiêu đề, dòng trạng thái máy chủ và thanh điều hướng mục ngang (`<nav aria-label="Agent Hub sections">` với sáu liên kết và `aria-current="page"` trên mục hiện tại). Thanh điều hướng dùng liên kết thường, không dùng vai trò `tablist`/`tab`, vì đây là các trang đích đầy đủ chứ không phải giao diện tab trong một trang. Dòng trạng thái máy chủ là một phần tử `role="status"` luôn có trên trang, nên trình đọc màn hình đọc trạng thái khi có câu trả lời. Cả sáu giao diện đều yêu cầu quyền quản trị; tài khoản bị từ chối chỉ nhận thông báo từ chối, không thấy nội dung quản trị, và mỗi giao diện giữ một tiêu đề chính. Bundle đã build trong `assets/admin/index.js` là script quản trị duy nhất cho các màn hình plugin và mục hồ sơ.

| Giao diện | Đường dẫn quản trị | Luồng và điều khiển chính |
|---|---|---|
| Overview | `admin.php?page=xnetvn-agent-hub-wp` | Danh sách năm mục với trạng thái thật từ `GET /status` (MCP Adapter, công tắc máy chủ, tài khoản Editor, khóa, ứng dụng; liên kết tới danh sách Users, Keys và Help; không có quyền `list_users` thì câu về tài khoản không có liên kết); ô `MCP endpoint` chỉ đọc kèm nút `Copy endpoint`; danh sách định nghĩa `Connection` và `Site`; chẩn đoán `Check Authorization header` (chỉ báo có/không, một request); liên kết help khi connection chưa sẵn sàng. |
| Keys | `admin.php?page=xnetvn-agent-hub-wp-keys` | Bảng theo phạm vi (`Name`, `Key ID`, `Owner`, `Risk tier`, `Toolsets`, `Created`, `Last used`, `Expires`, `Status`, `Actions`); một hàng bộ lọc cho quản trị (`state` `all`/`active`/`expired`/`revoked`, `owner`); nhóm tạo khóa (§7); hộp thoại xác nhận trước khi xoay vòng và thu hồi; hộp thoại bí mật chỉ đóng bằng **I have saved the key**; phân trang. |
| Activity | `admin.php?page=xnetvn-agent-hub-wp-activity` | Bộ lọc chỉ đọc gọn nhẹ `owner`, `key_id` (`[a-z2-7]{12}`), `ability`, `outcome` (`all`/`success`/`denied`/`error`/`invalid_input`/`rate_limited`/`auth_failed`), `after`/`before` (`datetime-local`, đổi sang UTC kèm thông báo múi giờ); bảng (`Time`, `User`, `Ability`, `Outcome`, `Transport`); điều khiển phân trang. Bộ lọc chỉ thu hẹp danh sách. |
| Tools | `admin.php?page=xnetvn-agent-hub-wp-tools` | Tra cứu catalog với tên truy cập được: `Search tools` (`type="search"`), `Toolset` và `Risk level` (`all`/`read`/`write`/`destructive`, không có tier admin); bộ đếm trực tiếp được thông báo qua `role="status"` và `aria-live="polite"`, trạng thái rỗng `No matching tools` và mục `Technical details`. Tiêu đề và mô tả công cụ luôn là tiếng Anh và mang `lang="en"`; câu về mức rủi ro theo ngôn ngữ của trang. Không có hành động chạy và không gọi MCP từ màn hình này. |
| Settings | `admin.php?page=xnetvn-agent-hub-wp-settings` | Sáu thẻ nhóm cho 24 cài đặt đã lưu (`enabled`, `tier_ceiling`, và các trường network, limits, audit, notifications, media; mặc định `enabled=false` và `tier_ceiling=write`, không còn `media_remote_*`): điều khiển native có nhãn, help, biên số, ghi chú danh sách và chế độ bật/tắt danh sách role. **Save settings** gọi `PUT /settings` với cookie nonce, không bao giờ dùng `options.php`; field sai hiện lỗi đã dịch ngay cạnh field, chọn theo thông báo tiếng Anh cố định trong `data.params`, giữ giá trị đã nhập và không lưu gì; thay đổi chưa lưu cảnh báo trước khi rời trang; help của tier ghi rằng mức write bao gồm chuyển bài viết vào thùng rác; cài đặt lưu bị hỏng hiện thông báo chỉ đọc chung. |
| Help | `admin.php?page=xnetvn-agent-hub-wp-help` | Bốn bước hướng dẫn (tạo khóa bằng một tài khoản không phải quản trị viên, kèm liên kết tới danh sách Users; sao chép một lần, cấu hình endpoint với header `Authorization: Bearer`, kiểm connection); endpoint sao chép được; mẫu `MCP_ENDPOINT=https://example.invalid/wp-json/xnetvn-agent-hub-wp/mcp` với `MCP_API_KEY` và `REDACTED`; gỡ sự cố `401`/`403`/`429`/`503`; liên kết thu hồi khẩn cấp tới Keys. |

---

## 5. Hồ Sơ và User-Edit

Kết xuất bởi `src/Admin/Pages.php` (`profile()`) và mục Keys React trên `profile.php` và `user-edit.php`, không lồng form trong form profile của WordPress. Mục này chỉ hiện khi chủ hồ sơ được phép dùng plugin và người xem là chủ sở hữu hoặc quản trị; người xem khác không thấy gì. Quản trị liệt kê mọi chủ sở hữu dùng giao diện Keys với `data-all="1"`; hồ sơ khóa cố định chủ sở hữu. Mục hồ sơ gắn component Keys trần, không dùng vỏ quản trị hay lượt đọc `/status`, và mọi điều khiển bên trong đều là `type="button"` nên Enter không gửi form profile WordPress.

- Tiêu đề `Agent Hub API Keys` với cùng bảng Keys, trạng thái và phân trang như §4.
- Hồ sơ của chính mình có thêm ô chọn thông báo (`Email me about key creation, administrator revocation, expiry and unusual use.`) chỉ lưu dưới nonce hồ sơ tường minh của chính chủ.
- Các field tạo khóa chỉ hiện cho chủ hiện tại có quyền dùng. Form ghi rõ hạn mặc định `min(90, max_key_lifetime_days)` và giữ giá trị đó ban đầu; field mật khẩu hiện tại chỉ hiện ở mức `destructive`, ngoài mục nâng cao.
- Tài khoản bị từ chối thấy lý do bảo vệ tài khoản và, chỉ khi `current_user_can('create_users')`, liên kết tới `user-new.php` để tạo tài khoản đủ điều kiện.

---

## 6. Trạng Thái Request (Busy, Error, Empty, Unknown)

Mọi mục đọc (`overview`, `activity`, `tools`, danh sách Keys) đều kết xuất cùng ba vùng; cả sáu giao diện quản trị và mục hồ sơ điều khiển chúng bằng bundle React đã build trong `assets/admin/index.js` (nguồn `resources/admin/`). Mã React không bao giờ ghi bí mật vào DOM trừ ô một lần ở §7.

- Busy: vùng chứa đặt `aria-busy="true"` và hiện `Loading…` (`data-loading`); cờ được xóa trong `finally` nên lượt đọc chậm vẫn thông báo tải mà không xóa hàng hiện tại.
- Error: `data-error` kèm nội dung lỗi và một nút `Try again` (`data-retry`) chỉ gửi đúng một GET đọc; mutation không bao giờ tự retry. Hết phiên (`401`/`403`) hướng dẫn tải lại và đăng nhập, không in lỗi thô. Thao tác khóa bị từ chối được giải thích theo mã trong response: sai mật khẩu hiện tại, thử quá nhiều lần, hoặc đã đủ số khóa đang hoạt động.
- Lỗi theo field của form khóa và của bộ lọc: tên khóa trống, sai mật khẩu, dải mạng mà máy chủ không thể nhận, và Owner ID, Key ID, Ability, From hoặc To viết sai đều hiện một câu cố định trong đoạn `role="alert"` ngay sau điều khiển, liên kết bằng `aria-describedby` và `aria-invalid="true"`. Giá trị đã nhập không bao giờ được lặp lại, focus chuyển tới field sai đầu tiên, và lỗi mất khi field thay đổi. Bộ lọc viết sai không gửi request và giữ nguyên các hàng; đổi một ô chọn chỉ báo lỗi mà không chuyển focus.
- Empty: `data-empty` (`No keys found.`, `No activity found.`, `No tools available.`, `No status data available.`). Chữ của Keys và Activity được ghi vào một phần tử `role="status"` luôn có trên trang, để trống khi danh sách đang tải hoặc có dòng, nên trình đọc màn hình đọc mỗi kết quả rỗng.
- Kết quả chưa xác định: response tạo hoặc xoay vòng bị mất không gửi request lần hai, thông báo `The result is uncertain: the request may have completed. Reload the list, and if the new key appears, revoke it. Do not create a replacement before checking.`, và tải lại danh sách. Field thiếu hoặc không đọc được hiển thị `Unavailable`; giá trị đã thu hồi hoặc chưa xác định hiển thị `REDACTED`. Request lỗi không bao giờ giữ bí mật hay mật khẩu trong state hoặc trang; chỉ dialog khóa đang mở hiện khóa một lần.
- Settings: lần lưu bị từ chối không lưu gì và giữ mọi chỉnh sửa trên trang, kể cả ở các field đúng; một thông báo phía trên các field nói rõ điều đó. Mỗi field sai hiện bản dịch của thông báo tiếng Anh cố định từ `PUT /settings` `data.params`, hoặc một câu chung khi thông báo không được biết, được focus và thông báo; điều khiển của nó trỏ tới thông báo bằng `aria-describedby` và có `aria-invalid="true"` trong lúc thông báo hiện; lỗi do trình duyệt kiểm cũng được liên kết như vậy. Rời trang với thay đổi chưa lưu có cảnh báo trước unload.

---

## 7. Bí Mật và Mật Khẩu (Hiển Thị Một Lần)

- Tạo và xoay vòng trả token đầy đủ một lần trong Modal WordPress (`data-secret-dialog`), focus ở ô bí mật: tiêu đề `Save your new key now`, cảnh báo gốc `This key is shown once. Closing this window clears it. Copy it now and store it securely.`, thêm câu khóa không bao giờ hiện lại sau khi dialog đóng, ô bí mật chỉ đọc (`data-secret`), nút `Copy key` và `I have saved the key`. Chỉ nút `I have saved the key` đóng dialog; `Escape` và bấm ra ngoài không đóng (`shouldCloseOnEsc`, `shouldCloseOnClickOutside` và `isDismissible` là false).
- Ô chỉ đọc là nơi duy nhất giữ bí mật; helper sao chép từ chối input gắn `data-secret` và không bao giờ truyền khóa vào `speak()`, notice, lỗi hay ảnh chụp. Assertion chỉ dùng boolean hoặc độ dài để trace không dính giá trị credential.
- Đóng, `pagehide` và request lỗi xóa khóa cùng mật khẩu hiện tại khỏi state và trang; đóng dialog gỡ nó khỏi cây DOM nên tải lại không còn phần tử `[data-secret]`.
- Tier rủi ro cao yêu cầu mật khẩu hiện tại: form tạo chỉ hiện `Current password` cho `destructive` ngoài mục nâng cao, và hộp thoại xác nhận (`data-action-dialog`) hiện nhóm mật khẩu cho cùng tier. Help tier ghi `Choose the lowest tier needed. Your current WordPress permissions still apply. Destructive keys require your current password.`

---

## 8. Bàn Phím, Reflow và RTL

- Bàn phím: mọi điều khiển ở §4–§7 đều tới và thao tác được bằng bàn phím; các `details` gỡ sự cố mở được bằng bàn phím; field Settings sai focus field lỗi đầu tiên, giữ giá trị đã nhập và nút Save bấm được, rồi thông báo lỗi cố định; `Escape` không đóng dialog khóa và chỉ `I have saved the key` đóng nó. Rời Settings có dữ liệu chưa lưu sẽ cảnh báo trước unload.
- Focus: vòng focus `outline: 2px solid #135e96` (`:focus-visible`); dialog bí mật và dialog hành động bẫy focus khi mở và trả focus về nút đã gọi khi đóng; dialog bí mật focus ô chỉ đọc khi mount; bảng giữ focus bàn phím qua các lần kiểm reflow. Sau khi xác nhận thu hồi hoặc xoay khóa, focus trở về nút đã mở dialog, hoặc về vùng bảng khi nút đó không còn; focus ở nguyên chỗ khi người dùng đã tự chuyển đi, và dialog bí mật tự trả focus. Sau khi chuyển trang và sau khi lưu, focus ở lại nút vừa nhấn: `Previous page`, `Next page` và `Save settings` dùng `aria-disabled="true"` thay cho `disabled` khi đang bận, các nút chuyển trang còn dùng ở trang đầu và trang cuối; khi đó nhấn nút không có tác dụng.
- Reflow: UI kiểm viewport `390px`, `768px`, `1440px` và reflow `320px` không tràn ngang cấp trang (`document.documentElement.scrollWidth - clientWidth <= 1`); tên dài, Unicode và endpoint tự xuống dòng (`overflow-wrap: anywhere`); bảng cuộn trong `.xnetvn-table-wrap` (`tabindex="0"`, `role="region"`).
- RTL: kiểm bố cục `right-to-left` giữ nội dung trong viewport; không cần stylesheet RTL riêng vì bố cục dùng luồng logic và selector `.xnetvn-` có phạm vi.
- Chuyển động: `prefers-reduced-motion: reduce` tắt chuyển động không cần thiết.

---

## 9. Mục Tiêu Đối Chiếu Kết Quả Quan Sát (Hồ Sơ Nghiệm Thu)

Không đọc một kiểm tự động xanh thành claim phát hành, hosted-CI, real-client, host hay production. Nghiệm thu toàn diện P13 (ba browser, hai single-site và multisite) được ghi nhận gần nhất ngày 2026-11-04 trên artifact trước audit; revision hiện tại đang chờ chạy lại. Bản ghi đó chỉ là bằng chứng cho Chromium: cấu hình khi ấy chạy mọi project trình duyệt bằng Chromium ([Hướng dẫn kiểm thử](../TESTING.md) §4.4).

| Claim | Mục tiêu | Kết quả quan sát trong revision này |
|---|---|---|
| Tuân thủ WCAG 2.2 AA | Tuân thủ WCAG 2.2 Level AA theo §2 | Chưa xác lập. Axe chỉ là tín hiệu; kiểm thủ công và kiểm trình đọc màn hình đang pending. |
| Kiểm axe tự động | 0 lỗi axe trên UI thay đổi | Kết quả theo từng lượt chạy; ghi revision, site, browser và role. Không claim pass cố định ở đây. |
| Flow/field/error sáu giao diện (§4–§7) | Khớp nguồn `resources/admin/` và bundle đã build dưới `assets/admin/` | Khớp hợp đồng đã ghi ở trên; bằng chứng runtime thuộc hồ sơ chạy trong [Hướng Dẫn Kiểm Thử](../TESTING.md). |
| Bàn phím, reflow (`390`/`768`/`1440`, `320`), RTL (§8) | Không tràn, giữ focus, RTL trong viewport | Kết quả theo từng lượt chạy; xem hồ sơ kiểm. |
| Nghiệm thu P13 (ba browser, hai site, multisite) | Ma trận xanh đầy đủ | Đã có bằng chứng ngày 2026-11-04 trên artifact trước audit; revision hiện tại đang chờ chạy lại. Chỉ Chromium. |
| Thủ công, trình đọc màn hình, real-client, hosted CI, host, production | Có evidence riêng | Chưa xác minh trong revision này; không suy ra từ `git diff --check` hay lượt chạy focused. |

Mỗi lượt chạy ghi thời điểm, revision, site (`wp69`/`wp71`), browser, role và lệnh; xem [Hướng Dẫn Kiểm Thử](../TESTING.md).
