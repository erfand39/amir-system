CREATE TABLE IF NOT EXISTS sms_codes (
  id CHAR(64) PRIMARY KEY,
  digest CHAR(64) NOT NULL,
  nonce CHAR(32) NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  INDEX idx_sms_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_outbox (
  seq BIGINT AUTO_INCREMENT PRIMARY KEY,
  id CHAR(64) NOT NULL UNIQUE,
  order_id VARCHAR(64) NOT NULL,
  event_name VARCHAR(32) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  attempts INTEGER NOT NULL DEFAULT 0,
  due_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY(order_id) REFERENCES orders(id),
  INDEX idx_sms_due (status,due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
