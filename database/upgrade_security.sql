-- ============================================================
-- NÂNG CẤP BẢO MẬT CHO DATABASE ĐANG CHẠY
-- Dùng khi database đã có dữ liệu thật. Cài mới thì chỉ cần import database.sql.
--
-- Cách chạy: phpMyAdmin -> chọn database -> Export (sao lưu trước!) -> Import file này.
-- Chạy lại nhiều lần không hỏng dữ liệu.
-- ============================================================

-- 1. Thêm cột giá đã chốt vào đơn hàng (nếu chưa có)
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'unit_price');
SET @ddl := IF(@has_col = 0,
    'ALTER TABLE `orders` ADD COLUMN `unit_price` DECIMAL(10,2) DEFAULT NULL COMMENT ''Giá 1 cuốn đã chốt lúc đặt, không đổi theo bài đăng'' AFTER `quantity`',
    'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Đơn cũ: lấy lại đúng số tiền người mua đã trả; chưa trả bằng ví thì lấy giá bài đăng hiện tại
UPDATE `orders` o
JOIN `hcmuepay_transactions` t ON t.order_id = o.id AND t.type = 'payment'
SET o.unit_price = ABS(t.amount) / o.quantity, o.updated_at = o.updated_at
WHERE o.unit_price IS NULL;

UPDATE `orders` o
JOIN `posts` p ON p.id = o.post_id
SET o.unit_price = p.price, o.updated_at = o.updated_at
WHERE o.unit_price IS NULL;

-- 3. Bảng lệnh nạp tiền PayOS
CREATE TABLE IF NOT EXISTS `hcmuepay_deposits` (
    `id`           INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`      INT NOT NULL,
    `order_code`   BIGINT UNSIGNED NOT NULL COMMENT 'orderCode gửi cho PayOS',
    `amount`       DECIMAL(15,2) NOT NULL,
    `status`       ENUM('pending','completed') NOT NULL DEFAULT 'pending',
    `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    UNIQUE KEY `unique_order_code` (`order_code`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Bảng giới hạn số lần thử
CREATE TABLE IF NOT EXISTS `security_attempts` (
    `id`         BIGINT AUTO_INCREMENT PRIMARY KEY,
    `bucket`     VARCHAR(40) NOT NULL COMMENT 'Loại thao tác: login, otp_mail, handover...',
    `who`        CHAR(64) NOT NULL COMMENT 'SHA-256 của email / IP / id',
    `created_at` INT UNSIGNED NOT NULL COMMENT 'Unix time',
    INDEX `idx_lookup` (`bucket`, `who`, `created_at`),
    INDEX `idx_cleanup` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. TỰ KIỂM TRA: các câu dưới chỉ xem, không sửa gì. Có dòng nào hiện ra thì cần admin xem lại bằng tay.
SELECT 'Ví âm tiền' AS canh_bao, user_id, balance, holding_balance
FROM `hcmuepay_wallets` WHERE balance < 0 OR holding_balance < 0;

SELECT 'Bài đăng giá âm' AS canh_bao, id, user_id, price FROM `posts` WHERE price < 0;

SELECT 'Đơn đã xong nhưng tiền còn kẹt ở số dư tạm giữ' AS canh_bao, w.user_id, w.holding_balance,
       (SELECT COALESCE(SUM(t.amount), 0) FROM `hcmuepay_transactions` t
         JOIN `orders` o ON o.id = t.order_id
        WHERE t.wallet_id = w.id AND t.type = 'receive' AND t.status = 'pending'
          AND o.status IN ('processing','delivering','disputed')) AS dang_giu_hop_le
FROM `hcmuepay_wallets` w
HAVING w.holding_balance <> dang_giu_hop_le;
