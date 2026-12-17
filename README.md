# PRISM Music — Hệ thống Nghe nhạc Trực tuyến & Quản lý Thuê bao Bản quyền

## 1. Giới thiệu dự án & Bài toán giải quyết

**PRISM Music** là ứng dụng web nghe nhạc trực tuyến (Music Streaming & Subscription Platform) được xây dựng bằng **PHP thuần (Native PHP)** và **MySQL**, mô phỏng trọn vẹn quy trình vận hành thực tế của một nền tảng âm nhạc số đa vai trò.

### Bài toán giải quyết
Các nền tảng phát nhạc trực tuyến không chỉ dừng lại ở việc phát âm thanh, mà phải giải quyết đồng thời 3 bài toán nghiệp vụ cốt lõi:
- **Quản lý thuê bao linh hoạt (Subscription Management):** Phân quyền trải nghiệm theo từng gói dịch vụ (Miễn phí có quảng cáo âm thanh, Cao Cấp 320kbps không quảng cáo, Gói Gia đình tối đa 6 thành viên dùng chung hóa đơn, Gói Sinh viên có quy trình xác minh thẻ sinh viên).
- **Kiểm duyệt & phân phối nội dung (Content & Licensing):** Cho phép các hãng đĩa/nhà cung cấp tải lên tác phẩm, gửi kiểm duyệt, quản lý hợp đồng bản quyền và theo dõi lượt nghe thực tế.
- **Đối soát & chi trả phí bản quyền (Royalty Settlement):** Tự động tổng hợp lượt nghe hợp lệ từ lịch sử phát nhạc (`lich_su_nghe`) theo hợp đồng để tính phí bản quyền hàng tháng, xuất phiếu đối soát và hóa đơn minh bạch.

---

## 2. Công nghệ sử dụng

- **Backend:** PHP 8.x (`strict_types=1`), kiến trúc tách lớp rõ ràng (`config/`, `includes/`, `api/`, phân vùng theo vai trò `admin/`, `customer/`, `provider/`, `auth/`).
- **Cơ sở dữ liệu:** MySQL / MariaDB (InnoDB, `utf8mb4_unicode_ci`) với **PDO Prepared Statements** chống SQL Injection.
- **Frontend:** HTML5, CSS3 tùy biến, Vanilla JavaScript (ES6+), Web Audio / HTML5 Audio Player, AJAX Fetch API (`/api/music.php`, `/api/notifications.php`).
- **Bảo mật & Tiện ích:**
  - Băm mật khẩu bằng **Bcrypt** (`password_hash` / `password_verify`) kèm kiểm tra độ mạnh mật khẩu.
  - Chống tấn công **CSRF** bằng token phiên (`prism_csrf_token` / `prism_verify_csrf`) và chống **XSS** khi render dữ liệu.
  - Gửi email **SMTP thuần PHP** (`includes/mailer.php`, hỗ trợ SSL/STARTTLS, UTF-8 Base64, không phụ thuộc thư viện ngoài) phục vụ luồng quên mật khẩu.
  - Tự động sao lưu cơ sở dữ liệu (`includes/backup_service.php`, `scripts/auto_backup.php`).
- **Môi trường phát triển:** XAMPP (Apache + MySQL + PHP).

---

## 3. Các vai trò và tính năng chính

Hệ thống phân quyền theo 3 vai trò độc lập (`vai_tro`):

### 3.1. Khách hàng (`khach_hang`)
- **Khám phá & Nghe nhạc:** Duyệt bài hát, album, nghệ sĩ, thể loại; tìm kiếm thời gian thực; trình phát nhạc tích hợp lời bài hát, danh sách chờ, tự động phát quảng cáo âm thanh với tài khoản Miễn phí.
- **Thư viện cá nhân:** Quản lý bài hát yêu thích, theo dõi nghệ sĩ, tạo/chỉnh sửa danh sách phát (Playlist), tải nhạc ngoại tuyến (đối với gói Cao Cấp/Gia đình/Sinh viên).
- **Quản lý gói dịch vụ & Thanh toán:** Đăng ký, gia hạn, nâng cấp, hủy/khôi phục tự động gia hạn gói; quản lý nhóm Gia đình (mời/chấp nhận thành viên); nộp hồ sơ xác minh thẻ Sinh viên; xem lịch sử giao dịch và hóa đơn điện tử.
- **Tài khoản & Thông báo:** Cập nhật hồ sơ, đổi mật khẩu, khôi phục mật khẩu qua email SMTP, nhận thông báo theo thời gian thực.

### 3.2. Nhà cung cấp nội dung (`nha_cung_cap`)
- **Tổng quan & Thống kê:** Theo dõi lượt nghe, xu hướng tăng trưởng và hiệu suất từng tác phẩm/nghệ sĩ thuộc danh mục quản lý.
- **Quản lý tác phẩm (`provider/works.php`):** Tải lên bài hát (audio, ảnh bìa, lời bài hát), tạo album và gửi quản trị viên kiểm duyệt.
- **Đối soát bản quyền (`provider/royalties.php`):** Theo dõi hợp đồng bản quyền, kỳ đối soát hàng tháng, trạng thái chi trả và xem/in phiếu đối soát bản quyền.

### 3.3. Quản trị viên (`quan_tri_vien`)
- **Bảng điều khiển & Báo cáo (`admin/index.php`, `admin/reports.php`):** Thống kê doanh thu, tăng trưởng thuê bao, lượt nghe toàn hệ thống và danh sách tác vụ chờ duyệt.
- **Kiểm duyệt nội dung & Sinh viên:** Duyệt/từ chối bài hát, album mới; phê duyệt hồ sơ thẻ sinh viên.
- **Quản lý gói dịch vụ, người dùng & nhóm Gia đình:** Thiết lập giá/quyền lợi gói cước, quản lý trạng thái tài khoản, theo dõi nhóm Gia đình và giao dịch thanh toán.
- **Hợp đồng & Phí bản quyền:** Quản lý đối tác nhà cung cấp, hợp đồng bản quyền, lập và thanh toán phiếu đối soát bản quyền định kỳ.
- **Cài đặt & Sao lưu hệ thống:** Cấu hình tham số hệ thống (VAT, số ngày nhắc hạn, lưu ảnh thẻ SV, số bản sao lưu) và sao lưu/khôi phục CSDL.

---

## 4. Cấu trúc thư mục

```text
prism/
├── admin/                  # Giao diện & nghiệp vụ Quản trị viên
├── api/                    # Endpoint JSON (phát nhạc, lịch sử nghe, thông báo)
├── assets/                 # Tài nguyên tĩnh (CSS, JS, ảnh bìa, audio, ads, lyrics)
├── auth/                   # Đăng nhập, đăng ký, đăng xuất, quên mật khẩu
├── backups/                # Thư mục lưu bản sao lưu CSDL tự động (bỏ qua *.sql trên Git)
├── config/                 # Cấu hình ứng dụng, kết nối DB và SMTP
│   ├── app.php             # Khởi tạo session, múi giờ, hằng số & nạp module cốt lõi
│   ├── database.example.php# Mẫu cấu hình kết nối MySQL (PDO)
│   └── mail.example.php    # Mẫu cấu hình gửi Email SMTP (Gmail App Password)
├── customer/               # Giao diện & nghiệp vụ Khách hàng
├── database/               # Cơ sở dữ liệu & script tạo dữ liệu mẫu
│   ├── prism_db.sql        # File SQL khởi tạo cấu trúc bảng & dữ liệu mẫu sạch
│   └── seed_real_data.php  # Script sinh dữ liệu mẫu kiểm thử (tùy chọn)
├── includes/               # Các dịch vụ dùng chung (auth, helpers, mailer, subscription, backup, layout)
├── provider/               # Giao diện & nghiệp vụ Nhà cung cấp nội dung
├── scripts/                # Script CLI hỗ trợ sao lưu tự động & tạo tài nguyên
├── uploads/                # Tệp người dùng tải lên (avatars, covers, songs, student_cards)
├── index.php               # Điểm vào chính (tự động điều hướng theo vai trò)
├── .gitignore              # Loại trừ file cấu hình nhạy cảm, backup và file rác
└── README.md               # Tài liệu hướng dẫn dự án
```

---

## 5. Hướng dẫn cài đặt và chạy trên XAMPP

### Yêu cầu hệ thống
- **XAMPP** (PHP >= 8.0, Apache, MySQL / MariaDB)
- Phần mở rộng PHP: `pdo_mysql`, `openssl` (cần thiết nếu sử dụng tính năng gửi email SMTP).

### Các bước cài đặt

**Bước 1: Sao chép mã nguồn vào thư mục web của XAMPP**
Clone hoặc giải nén dự án vào thư mục `htdocs` của XAMPP với tên thư mục là `prism`:
```bash
cd C:\xampp\htdocs
git clone <URL_REPOSITORY_CUA_BAN> prism
```
> *Lưu ý:* Nếu đặt tên thư mục khác `prism`, hãy cập nhật hằng số `PRISM_BASE_URL` trong file `config/app.php`.

**Bước 2: Tạo cơ sở dữ liệu và import file `.sql`**
1. Mở **XAMPP Control Panel** và khởi động **Apache** cùng **MySQL**.
2. Truy cập **phpMyAdmin** tại `http://localhost/phpmyadmin`.
3. Tạo một cơ sở dữ liệu mới tên `prism_subscription_db` với bảng mã `utf8mb4_unicode_ci`.
4. Chọn database `prism_subscription_db` → mở tab **Import (Nhập)** → chọn file `database/prism_db.sql` → nhấn **Go / Import**.

**Bước 3: Tạo file cấu hình từ các file mẫu (`.example`)**
Trong thư mục `config/`, sao chép và đổi tên các file mẫu sau:

1. **Cấu hình cơ sở dữ liệu:**
   - Đổi tên (hoặc copy) `config/database.example.php` thành `config/database.php`.
   - Mở `config/database.php` và điền thông tin MySQL (mặc định trên XAMPP):
     ```php
     $username = 'root';
     $password = '';
     ```

2. **Cấu hình gửi Email SMTP (tùy chọn — dùng cho chức năng Quên mật khẩu):**
   - Đổi tên (hoặc copy) `config/mail.example.php` thành `config/mail.php`.
   - Điền địa chỉ Gmail và **App Password** (16 ký tự) của bạn vào các placeholder `YOUR_GMAIL_ADDRESS@gmail.com` và `YOUR_GMAIL_APP_PASSWORD`.
   - Nếu chưa cần test gửi email, bạn vẫn có thể chạy toàn bộ các tính năng khác bình thường.

**Bước 4: Khởi chạy ứng dụng**
Mở trình duyệt và truy cập:
```text
http://localhost/prism
```

### Tài khoản mẫu để trải nghiệm nhanh

| Vai trò | Tên đăng nhập / Email | Mật khẩu | Ghi chú |
| :--- | :--- | :--- | :--- |
| **Quản trị viên** | `admin` / `admin@prismmusic.vn` | `Admin2026` | Toàn quyền quản trị hệ thống |
| **Nhà cung cấp** | `provider2` / `provider2@prismmusic.vn` | `Provider2026` | V-Pop Prime Entertainment |
| **Khách hàng (VIP)** | `khach_vip` / `vip@prismmusic.vn` | `Prism2026` | Gói Cao Cấp 320kbps, không quảng cáo |
| **Khách hàng (Free)** | `khach_free` / `free@prismmusic.vn` | `Prism2026` | Gói Miễn phí 128kbps, có quảng cáo |
| **Khách hàng (Gia đình)** | `khach_giadinh` / `giadinh@prismmusic.vn` | `Prism2026` | Chủ nhóm Gia đình |
| **Khách hàng (Sinh viên)** | `khach_sinhvien` / `sinhvien@prismmusic.vn` | `Prism2026` | Tài khoản có hồ sơ xác minh SV |
