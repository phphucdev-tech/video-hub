# 🎬 Video Hub (Termux Optimized)

[![CI/CD](https://github.com/phphucdev-tech/video-hub/actions/workflows/deploy.yml/badge.svg)](https://github.com/phphucdev-tech/video-hub/actions/workflows/deploy.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![PHP Version](https://img.shields.io/badge/PHP-8.1+-777bb4.svg)](https://www.php.net/)

**Video Hub** là một trung tâm giải trí đa phương tiện cá nhân, gọn nhẹ, được tối ưu hóa đặc biệt để chạy trên **Android (Termux)** và các máy chủ có tài nguyên thấp. Với giao diện tối giản theo phong cách thiết kế hiện đại, Video Hub cho phép bạn quản lý, xem và chia sẻ kho video cá nhân một cách mượt mà nhất qua mạng nội bộ hoặc Internet (via Cloudflare/Ngrok).

---

## ✨ Tính năng nổi bật

-   **🎨 UI/UX Hiện đại:** Thiết kế theo phong cách Minimalist, giao diện tối, chữ **Archivo** + **JetBrains Mono**, thẻ video khung 3:4 hợp với video quay dọc.
-   **📱 Tối ưu hóa Termux:** Khả năng xử lý 4-worker mượt mà trên điện thoại Android, tự động nhận diện bộ nhớ ngoài (`/storage/emulated/0/Videos`).
-   **🖼️ Smart Thumbnails:** Tự động tạo ảnh thu nhỏ (thumbnails) cực nhanh bằng logic Canvas ngầm hoặc Server-side (FFmpeg).
-   **⏯️ Player Chuyên nghiệp:** Trình phát video tùy chỉnh hỗ trợ Seek, điều chỉnh tốc độ (0.5x - 2.0x), Picture-in-Picture (PIP) và ghi nhớ tiến trình xem.
-   **📂 Quản lý thông minh:** Các tab chế độ xem: Tất cả, Yêu thích, Lịch sử và Gợi ý. Cho phép đổi tên video trực tiếp trên giao diện web.
-   **🚀 Upload siêu lớn:** Tải file tới **20 GB** (chỉnh `max_upload_bytes`), chia chunk 16 MB, tối đa 3 chunk song song, **tải tiếp sau khi mất mạng hoặc tải lại trang** (chọn lại đúng file), kiểm tra dung lượng trống trước khi tải, tự tạo thumbnail + `faststart` bằng FFmpeg sau khi tải xong.
-   **⚙️ Tự động hóa CI/CD:** Tích hợp sẵn GitHub Actions giúp tự động Deploy code lên điện thoại qua Tailscale SSH ngay khi bạn nhấn Push.

---

## 🛠️ Yêu cầu hệ thống

-   **Hệ điều hành:** Linux, Windows, macOS hoặc Android (Termux).
-   **Môi trường:** PHP 8.1 trở lên.
-   **Tùy chọn:** FFmpeg (để tạo thumbnail chuyên sâu hơn).

---

## 🚀 Hướng dẫn cài đặt nhanh trên Termux

Mở ứng dụng Termux trên Android và chạy chuỗi lệnh sau:

```bash
# Cập nhật hệ thống
pkg update && pkg upgrade -y

# Cài đặt PHP và Git
pkg install php git ffmpeg -y

# Clone dự án
git clone https://github.com/phphucdev-tech/video-hub.git
cd video-hub

# Cấp quyền bộ nhớ (để web thấy được video trong máy)
termux-setup-storage

# Khởi động server (Mặc định cổng 8080)
nohup php -d upload_max_filesize=10000M -d post_max_size=10000M -d memory_limit=512M -S 0.0.0.0:8080 -t . > server.log 2>&1 &
```

Bây giờ hãy mở trình duyệt và truy cập: `http://localhost:8080`

---

## 📂 Cấu trúc dự án

-   `index.php`: Giao diện thư viện video chính.
-   `player.php`: Trình phát video tùy chỉnh.
-   `api.php`: Backend xử lý danh sách, luồng video, thumbnails và quản lý tệp.
-   `config.php`: Cấu hình đường dẫn, giới hạn dung lượng và mật khẩu (không commit; copy từ `config.example.php`).
-   `lib.php`: Helper dùng chung: kiểm tra đường dẫn video, secret, khóa file, JSON response.
-   `partials/`: Icon SVG, font, các hộp thoại dùng chung.
-   `scanner.php`: Công cụ quét video hiệu năng cao chạy dưới nền.
-   `assets/`: CSS và JS (một file `app.js`, không cần build).
-   `.github/`: Chứa workflow CI/CD tự động hóa.

---

## 🛡️ Bảo mật

-   Mật khẩu: biến môi trường `VHHUB_PASSWORD` hoặc sửa trong `config.php`. Đăng nhập sai 5 lần trong 15 phút sẽ bị khóa 15 phút theo IP.
-   Secret ký cookie và link chia sẻ được sinh ngẫu nhiên lần đầu chạy, lưu ở `../.vhhub_secret` (ngoài thư mục web). Xóa file này = mọi người phải đăng nhập lại và mọi link chia sẻ cũ hết hiệu lực.
-   nginx **bắt buộc** chặn truy cập trực tiếp `videos/`, `thumbnails/`, file ẩn (`.git`) và `*.json|*.log` — xem `nginx.conf.example`. Không dùng `php -S` để public ra Internet.

Bạn có thể cấu hình mật khẩu truy cập trong file `config.php`:
```php
define('VHHUB_PASSWORD', 'mat-khau-cua-ban');
```

---

## 🤝 Đóng góp

Mọi đóng góp nhằm cải thiện giao diện hoặc tính năng đều được hoan nghênh. Vui lòng Fork dự án và tạo Pull Request.

---

## 📄 Giấy phép

Dự án được phát hành dưới giấy phép **MIT**. Tự do sử dụng cho mục đích cá nhân và thương mại.

---
*Dự án được phát triển và duy trì bởi [Hoàng Phúc](https://github.com/phphucdev-tech).*
