-- 在 Serv00 面板的 phpMyAdmin 里选中你的数据库，粘贴执行一次即可。
-- api.php 首次运行时也会自动建表，这份 SQL 主要是让你看清表结构。

CREATE TABLE IF NOT EXISTS comments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_slug VARCHAR(191) NOT NULL,
  nickname VARCHAR(30) NOT NULL DEFAULT '匿名',
  content VARCHAR(1000) NOT NULL,
  status ENUM('approved','pending') NOT NULL DEFAULT 'approved',
  ip_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_slug_status (post_slug, status, created_at),
  INDEX idx_ip_time (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS page_views (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  path VARCHAR(191) NOT NULL,
  visitor_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_path_time (path, created_at),
  INDEX idx_visitor (visitor_hash, path, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
