# Deploy Guide

## Máy chủ chính: OCI VM `e2-micro-1` (vh.example.com)

| Thành phần | Vị trí |
|---|---|
| Code | `/srv/vhhub/app` (ubuntu:www-data, chỉ đọc với PHP) |
| Thư viện | Block volume 100 GB mount `/srv/vhhub-store` (`videos/`, `thumbnails/`, `titles.json`, `local.secret`) |
| Mật khẩu + secret | `/etc/vhhub/env` (root, 600), nạp vào php-fpm qua systemd drop-in |
| Web | nginx `127.0.0.1:8080` → php8.3-fpm pool `vhhub` (ondemand, 4 worker); video gửi bằng X-Accel-Redirect |
| Public | `cloudflared.service`, tunnel `vh-oci`. Firewall VM chỉ mở SSH (22) |

Cấu hình nằm trong `deploy/oci/`. Deploy code + cấu hình (chạy trong WSL, key ở `~/.ssh/vhhub_oci`):

```bash
deploy/oci/deploy.sh
```

Script không đụng tới thư viện và `/etc/vhhub/env`; nó từ chối chạy nếu env thiếu mật khẩu hoặc secret.

Đổi mật khẩu web: sửa `VHHUB_PASSWORD` trong `/etc/vhhub/env` rồi `sudo systemctl restart php8.3-fpm`.

Chuyển public về PC (dự phòng), rồi chạy `run-public.bat`:

```bat
cloudflared --config "%USERPROFILE%\.cloudflared\config-vh.yml" tunnel route dns --overwrite-dns <TUNNEL_ID> vh.example.com
```

Luôn truyền `--config` của đúng tunnel: `~/.cloudflared/config.yml` mặc định khai báo một tunnel khác, và cloudflared ưu tiên nó hơn tham số trên dòng lệnh.

Chống Oracle thu hồi máy "nhàn rỗi": `oci-keepalive.timer` chạy 3 đợt CPU ưu tiên thấp mỗi đêm (01:00, 03:00, 05:00 giờ VN, 55 phút mỗi đợt). OCI ghi nhận khoảng 35 % CPU trong mỗi đợt, web không chậm đi. Xem lịch: `systemctl list-timers oci-keepalive.timer`; tắt: `sudo systemctl disable --now oci-keepalive.timer`.

---

# Termux (điện thoại)

Bản đầu tiên chạy trên Android qua Termux (nginx + php-fpm). Cài bằng `setup-nginx-termux.sh`, tắt bằng `stop-nginx-termux.sh`; cấu hình mẫu trong `nginx.conf.example`. Thư viện mặc định đọc thêm `/storage/emulated/0/Videos` nếu có (`termux-setup-storage` để cấp quyền).
