# VHHub

[![CI](https://github.com/phphucdev-tech/video-hub/actions/workflows/ci.yml/badge.svg)](https://github.com/phphucdev-tech/video-hub/actions/workflows/ci.yml)

Thư viện video cá nhân tự host: xem, tìm, tải lên file tới 20 GB và chia sẻ link xem cho người khác. PHP thuần, không framework, không bước build. Đang chạy 24/7 trên một VM Oracle Cloud Always Free (1 GB RAM) sau Cloudflare Tunnel; bản đầu tiên chạy trên điện thoại Android qua Termux.

| Thư viện | Trình phát | Điện thoại |
| --- | --- | --- |
| ![Thư viện](docs/screenshots/library.webp) | ![Trình phát](docs/screenshots/player.webp) | ![Điện thoại](docs/screenshots/mobile.webp) |

<sub>Ảnh chụp dùng video mẫu tạo bằng FFmpeg.</sub>

## Điểm chính

- **Tải lên file lớn, tải tiếp được**: chia chunk 16 MB, 3 chunk song song, mỗi phiên tải có khóa file riêng. Mất mạng hoặc tải lại trang thì chọn lại file và tải tiếp từ chunk còn thiếu. Kiểm tra dung lượng trống trước khi nhận, dọn phiên bỏ dở sau 7 ngày. Xong thì FFmpeg chạy nền: `faststart` để phát ngay và tạo thumbnail.
- **Phát video**: hỗ trợ HTTP Range để tua. Trên nginx, PHP chỉ kiểm tra quyền, còn file do nginx gửi qua `X-Accel-Redirect`, nên worker PHP không bị giữ suốt lúc stream. Trình phát tự viết: tốc độ 0.5–2x, Picture-in-Picture, nhớ vị trí đang xem.
- **Thư viện**: 3 kiểu hiển thị, sắp xếp, tìm kiếm, yêu thích, lịch sử xem, gợi ý, đổi tên hiển thị, xóa nhiều file, chế độ che ảnh thumbnail.
- **Chia sẻ**: link xem công khai ký HMAC-SHA256 theo từng file. Người nhận không cần mật khẩu và không xem được file khác.

## Bảo mật

- Một mật khẩu cho cả thư viện, lấy từ biến môi trường. Cookie phiên được ký, đặt `HttpOnly`/`SameSite`. Sai 5 lần trong 15 phút thì khóa IP đó 15 phút.
- Secret ký cookie và link được sinh ngẫu nhiên ở lần chạy đầu, nằm ngoài thư mục web.
- Mọi đường dẫn video đi qua `vh_resolve_video_path` (realpath và phải nằm trong thư mục được phép). Tên file tải lên được làm sạch.
- Thư viện, thumbnail và dữ liệu nằm ngoài web root. nginx (`deploy/oci/nginx-vhhub.conf`) chỉ cho truy cập các trang vào và `assets/`. `dev-router.php` áp cùng luật đó khi chạy `php -S`.
- Ghi `titles.json` và secret đều qua `flock`, nên nhiều request cùng lúc không làm hỏng file.

## Kiến trúc

```mermaid
flowchart LR
  B[Trình duyệt] -->|HTTPS| CF[Cloudflare]
  CF -->|Tunnel| NG[nginx 127.0.0.1:8080]
  NG -->|*.php| FPM[php-fpm 8.3<br/>pool ondemand]
  NG -->|X-Accel-Redirect| VOL[(Block volume<br/>videos, thumbnails)]
  FPM --> VOL
  FPM -->|chạy nền| FF[FFmpeg]
  VOL -->|backup hằng đêm| PC[(Máy ở nhà)]
```

| Tệp | Việc |
| --- | --- |
| `index.php`, `player.php`, `share.php` | Thư viện, trình phát, trang xem link chia sẻ |
| `api.php` | API JSON: danh sách, stream, thumbnail, đổi tên, xóa, tải lên theo chunk, link chia sẻ |
| `auth.php`, `lib.php` | Đăng nhập, khóa theo IP, ký cookie/link, khóa file, kiểm tra đường dẫn |
| `scanner.php` | Quét thư viện và tạo thumbnail chạy nền |
| `assets/app.js` | Toàn bộ giao diện, JavaScript thuần |
| `deploy/oci/` | nginx, php-fpm, cloudflared, systemd timer, script deploy và backup |
| `pc-server/` | Chạy dự phòng trên Windows (Apache) |

## Chạy trên máy

Cần PHP 8.1+ (FFmpeg không bắt buộc, chỉ để tạo thumbnail).

```sh
cp config.example.php config.php
VHHUB_PASSWORD=doi-mat-khau php -S 127.0.0.1:8080 dev-router.php
```

Video đặt trong `videos/` hoặc trỏ `VHHUB_VIDEO_DIR` tới thư mục khác. Windows: `run-web.bat`.

## Triển khai

`deploy/oci/deploy.sh` đồng bộ code và cấu hình lên VM, không đụng vào thư viện và file env. Một systemd timer giữ VM trên ngưỡng "nhàn rỗi" để Oracle không thu hồi, một timer khác kéo backup thư viện về máy ở nhà. Chi tiết: [DEPLOY.md](DEPLOY.md).

CI lint toàn bộ file PHP mỗi lần push và mỗi pull request.

## Giấy phép

Mã nguồn công khai để tham khảo, không cấp quyền sử dụng lại. Xem [LICENSE](LICENSE).
