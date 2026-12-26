# ADR-0019: Chính sách cổng độ bao phủ

Trạng thái: Accepted (2026-10-31). Chủ dự án đã rà mô hình ngưỡng ngày 2026-10-31 và chọn chính sách 1.0 đã ghi trong tài liệu thay vì các con số chặt hơn mà cổng CI khai ngày 2026-10-28. Đã sửa đổi ngày 2026-11-05 (A1), 2026-12-02 (A2), 2026-12-25 (A3, A4) và 2026-12-26 (A5, A6). Bản tiếng Anh (`docs/en/adr/0019-coverage-policy.md`) là nguồn chuẩn.

## Bối cảnh

Commit `1d58adb` đưa ngưỡng độ bao phủ dạng số vào `.github/scripts/CoverageGate.php`. Các con số bị áp là `combined.overall >= 95`, `combined.Domain|Auth|Policy >= 90`, `unit.overall >= 80`, bốn bộ integration `>= 70`, `unit.Domain|PureAuth >= 90`, kèm so sánh không giảm so với `.ecc/coverage/M1-lines.json` (nay là `.github/coverage/M1-lines.json`).

Lượt đo độ bao phủ gốc trên `0882134` cho `combined.overall 6533/7857 = 83.15%`, `combined.Auth 391/435 = 89.89%` và `unit.overall 1416/7841 = 18.06%`. Cổng chưa từng xanh trên `main`, nên mọi pull request đều thừa hưởng một job bắt buộc đỏ.

Hai nguồn của dự án không khớp với cổng:

- `docs/en/TESTING.md` §1 và `docs/vi/TESTING.md` §1 cam kết 90% cho `Domain`, `Auth`, `Policy` và **80% toàn dự án** cho bản phát hành, không phải 95% gộp và không phải 80% cho từng bộ unit.
- `.ecc/coverage/M1-lines.json` (nay là `.github/coverage/M1-lines.json`) ghi `unit.overall 572/2794 = 20.47%`. Bộ unit không phải bộ lọc toàn plugin: bốn bộ integration mới chạy trên runtime WordPress. Vì vậy sàn 80% cho unit mâu thuẫn với baseline đã ghi và với thiết kế đã tài liệu hoá.

Cổng độ bao phủ là tín hiệu chất lượng phát hành, không thay thế kiểm thử hành vi. Hạ một sàn mà bỏ quy tắc chống giảm sẽ che mất suy giảm thật.

## Quyết định

- D1 (chủ dự án, 2026-10-31): áp ngưỡng 1.0 đã ghi trong tài liệu cho từng pull request:
  - `combined.overall >= 80`
  - `combined.Domain >= 90`, `combined.Auth >= 90`, `combined.Policy >= 90`
  - mỗi bộ integration `>= 70`
  - `unit.Domain >= 90`, `unit.PureAuth >= 90`
- D2 (chủ dự án, 2026-10-31): bỏ sàn tuyệt đối `unit.overall >= 80`. Bộ unit giữ so sánh không giảm so với baseline `572/2794` thay vì một mục tiêu tuyệt đối mà bộ này chưa từng được thiết kế để đạt.
- D3: giữ quy tắc không giảm cho mọi chỉ số có trong baseline: `combined.overall`, `combined.Domain`, `combined.Auth`, `combined.Policy`, `unit.Domain`, `unit.PureAuth` và `unit.overall`.
- D4: giữ hợp đồng skip chấp nhận đúng 22 skip single-site và 11 skip multisite cho các ca không chạy được ở site
  đó, và từ chối mọi số skip khác. 22 skip single-site gồm 11 ca chỉ dành cho multisite và 11 ca `RoleSeoStabilityTest`
  chỉ chạy trên lab; lượt multisite chỉ bỏ qua 11 ca chỉ chạy trên lab. Đây là các con số mà cổng thực thi
  trong `.github/scripts/CoverageGate.php`. Sửa đổi A2 giải thích con số 31 trước đây, A3 giải thích con số 27, A4
  con số single-site 22 và con số multisite 12 trước đây, và A6 con số multisite 11 hiện tại.
- D5: không hạ ngưỡng nào lần nữa nếu không có quyết định mới của chủ dự án và một ADR thay thế.

## Sửa đổi

- A1 (chủ dự án, 2026-11-05): pull request chỉ đổi tài liệu được miễn thu thập coverage. Việc miễn trừ dùng cùng danh sách cho phép với cổng nguồn (`docs/**`, `README.md`, `CONTRIBUTING.md`, `SECURITY.md`, `SUPPORT.md`, `CODE_OF_CONDUCT.md`, `CHANGELOG.md` ở gốc). Mọi pull request khác giữ nguyên D1–D4. Check bắt buộc báo thành công kèm ghi chú rõ ràng và không bao giờ tuyên bố có số đo. Việc miễn trừ không hạ ngưỡng nào, không đổi yêu cầu coverage khi phát hành và không nới quy tắc chống hồi quy cho thay đổi mã nguồn.

## Hệ quả

- Cổng nay khớp với `docs/en/TESTING.md` và `docs/vi/TESTING.md`; tài liệu mô tả tường minh các con số đang bị áp.
- Khôi phục các chỉ số không giảm đòi hỏi kiểm thử hành vi mới thay vì sửa ngưỡng: `tests/Unit/Abilities/RegistryTest.php`, `tests/Unit/Abilities/OutputPipelineTest.php`, `tests/Unit/Auth/ServiceWiringTest.php`, `tests/Unit/Domain/ValueObjectGuardsTest.php` và fixture idempotent `tests/Support/StandaloneWordPressError.php`.
- Bằng chứng cục bộ tại lần thay đổi này: `unit.overall 1627/7846 = 20.74%` (trên baseline `20.47%`), `combined.overall 6574/7862 = 83.62%`, `combined.Auth 395/435 = 90.81%`, `combined.Domain 68/69 = 98.55%`, `unit.Domain 68/69 = 98.55%`.
- Nâng số về sau là bánh cóc bình thường: thêm test trước, rồi đổi ADR này và đổi cổng trong cùng một pull request đã review. Các con số 95/80 có thể trở lại làm cổng phát hành khi mã nguồn đạt tới chúng bằng bằng chứng đo được.
- Cổng vẫn là kiểm tra số trên số dòng đo được. Nó không thay thế nghiệm thu integration, runtime, client hay production.
- A2 (chủ dự án, 2026-12-02): chấp nhận 31 skip single-site thay cho 17, vì gói sửa lỗi thêm 14 ca kiểm thử thật sự không chạy được ở single-site: 3 ca được bảo vệ bởi ba chỗ gọi `skipWithoutMultisite()` mới, 1 ca được bảo vệ bởi chỗ gọi `skipWithoutMultisite()` đã có sẵn, và 10 ca mang guard `! is_multisite()` trực tiếp trên 6 vị trí guard trực tiếp phân biệt. Tổng cộng 10 vị trí guard phân biệt phủ 14 ca (4 helper, 6 trực tiếp), nên số ca và số vị trí guard khác nhau. Con số multisite giữ nguyên 12. Không hạ ngưỡng phần trăm coverage nào, và quy tắc không giảm vẫn giữ nguyên.
- A3 (2026-12-25, cùng ADR-0021): chấp nhận 27 skip single-site thay cho 31. Việc bỏ khóa website bỏ sáu ca chỉ dành cho multisite, và hai ca trong đó được giữ tiếp dưới dạng ca cho khóa của tài khoản trong `AuditQueryTest` và `MultisiteTest`. Đo bằng toàn bộ bộ integration trên WordPress 6.9 với thư mục kiểm thử mà wp-env dùng: 454 test, 27 skip ở single-site và 12 skip ở multisite. Con số multisite giữ nguyên 12. Không hạ ngưỡng phần trăm coverage nào, và quy tắc không giảm vẫn giữ nguyên.
- A4 (2026-12-25, cùng ADR-0021): chấp nhận 22 skip single-site thay cho 27. Việc bỏ các công cụ quản trị người dùng đã xóa bài kiểm thử tích hợp bảo vệ người dùng đa site cùng năm ca chỉ dành cho multisite, nên còn 10 ca chỉ dành cho multisite; cộng 11 ca `RoleSeoStabilityTest` chỉ chạy trên lab và 1 ca cần bảng nhật ký thành 22 ca single-site. Con số multisite giữ nguyên 12. Đo trong lab từ xa trên WordPress 6.9, toàn bộ bộ integration cho `Tests: 419, Skipped: 11` ở single-site và `Tests: 419, Skipped: 1` ở multisite, vì ở đó `RoleSeoStabilityTest` chạy và bảng nhật ký có sẵn; các con số của cổng mô tả bộ wp-env, nơi 11 ca chỉ chạy lab bị bỏ qua và bảng nhật ký không có, như ở A3. Không hạ ngưỡng phần trăm coverage nào, và quy tắc không giảm vẫn giữ nguyên.
- A5 (2026-12-26, cùng ADR-0022): con số skip single-site và multisite giữ nguyên 22 và 12 sau khi bỏ công cụ tải từ xa, bài kiểm thử tích hợp của nó và bộ kiểm thử mạng riêng, vì không bài nào có skip mong đợi. Đo trong lab từ xa trên WordPress 6.9, toàn bộ bộ integration cho `Tests: 406, Skipped: 11` ở single-site và `Tests: 406, Skipped: 1` ở multisite: `RoleSeoStabilityTest` chạy trong lab và bảng nhật ký có sẵn, nên chỉ còn 10 ca chỉ dành cho multisite bị bỏ qua ở single-site và 1 ca bảng nhật ký ở multisite. Ở wp-env, các con số cổng không đổi vẫn đếm 11 ca `RoleSeoStabilityTest` chỉ chạy lab và 1 ca bảng nhật ký ở cả hai chế độ, cộng 10 ca chỉ dành cho multisite ở single-site. Không hạ ngưỡng phần trăm coverage nào, và quy tắc không giảm vẫn giữ nguyên.
- A6 (2026-12-26, cùng BUG_v1.0_2026-12-25_02): chấp nhận 11 skip multisite thay cho 12, trong khi con số single-site giữ nguyên 22. Bản sửa lỗi thêm ca chỉ dành cho multisite `UninstallTest::test_network_uninstall_keeps_the_site_with_unreadable_settings`, nâng số ca chỉ dành cho multisite từ 10 lên 11, và `UsersPackTest::test_canary_absent_from_audit` chạy thay vì bị bỏ qua, nên single-site vẫn là 11 + 11 = 22 và multisite là 11. Đo trên ma trận wp-env hosted tại `3293096` (lượt Native coverage `51866777488`): `Tests: 429, Assertions: 7726, Skipped: 22` ở cả hai lượt single-site và `Tests: 429, Assertions: 7807, Skipped: 11` ở cả hai lượt multisite. Không hạ ngưỡng phần trăm coverage nào, và quy tắc không giảm vẫn giữ nguyên.
