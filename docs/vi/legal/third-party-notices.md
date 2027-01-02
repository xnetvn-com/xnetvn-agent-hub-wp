# Thông Cáo Bản Quyền Phần Mềm Bên Thứ Ba (Third-Party Notices)

> **Thông báo ghi nhận bản quyền và giấy phép của các thư viện phần mềm bên thứ ba được sử dụng trong dự án xNetVN Agent Hub WP.**

---

Dự án này sử dụng các phần mềm mã nguồn mở bên thứ ba sau đây; không phần mềm nào trong số đó nằm trong tệp ZIP phát hành. Tệp ZIP có chứa autoloader do Composer tạo ra và các hàm trợ giúp module ngắn do esbuild thêm vào, cả hai theo giấy phép MIT. Chúng tôi xin trân trọng ghi nhận và cảm ơn các tác giả cùng cộng đồng mã nguồn mở:

---

## 1. WordPress MCP Adapter (`mcp-adapter`)
- **Tác giả:** WordPress Core Contributors / Automattic
- **Giấy phép:** GPL-2.0-or-later
- **Mô tả:** Plugin adapter chính thức chuyển đổi giao thức Model Context Protocol (MCP) sang WordPress Abilities API.

---

## 2. Các Thư Viện Phát Triển & Kiểm Thử PHP (Development Dependencies)

### 2.1 PHPUnit
- **Tác giả:** Sebastian Bergmann
- **Giấy phép:** BSD-3-Clause
- **Liên kết:** https://phpunit.de/

### 2.2 Brain Monkey & Mockery
- **Brain Monkey:** Copyright (c) Giuseppe Mazzapica (MIT License).
- **Mockery:** Copyright (c) Pádraic Brady, Dave Marshall (BSD-3-Clause License).
- **Mô tả:** Khung giả lập (Mocking framework) cho Unit testing môi trường WordPress.

### 2.3 Opis JSON Schema
- **Tác giả:** Sorin Sarca và Marius Sarca
- **Giấy phép:** Apache-2.0
- **Liên kết:** https://opis.io/json-schema

### 2.4 PHPStan
- **Tác giả:** Ondřej Mirtes
- **Giấy phép:** MIT License
- **Liên kết:** https://phpstan.org/

### 2.5 WordPress Coding Standards (WPCS)
- **Tác giả:** WordPress Core Contributors
- **Giấy phép:** MIT License

---

## 3. Các Thư Viện Kiểm Thử Giao Diện & E2E (Node.js Dependencies)

### 3.1 Playwright
- **Tác giả:** Microsoft Corporation
- **Giấy phép:** Apache-2.0
- **Liên kết:** https://playwright.dev/

### 3.2 Axe Core Playwright (`@axe-core/playwright`)
- **Tác giả:** Deque Systems, Inc.
- **Giấy phép:** MPL-2.0 (Mozilla Public License 2.0)
- **Mô tả:** Công cụ tự động hóa kiểm tra tiếp cận người dùng (Accessibility Testing) chuẩn WCAG 2.2.
