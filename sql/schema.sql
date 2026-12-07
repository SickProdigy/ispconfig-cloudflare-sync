-- SPDX-License-Identifier: GPL-3.0-only
CREATE TABLE IF NOT EXISTS cloudflare_sync_zone (
  soa_id int unsigned NOT NULL PRIMARY KEY,
  cloudflare_zone char(32) NOT NULL,
  token_box mediumtext NOT NULL,
  bound_group int unsigned NOT NULL,
  editor_user int unsigned NOT NULL,
  connection_id int unsigned NOT NULL DEFAULT 0,
  connection_revision bigint unsigned NOT NULL DEFAULT 0,
  binding_revision bigint unsigned NOT NULL DEFAULT 0,
  connection_owner int unsigned NOT NULL DEFAULT 0,
  enabled tinyint NOT NULL DEFAULT 0,
  generation bigint unsigned NOT NULL DEFAULT 1,
  pending tinyint NOT NULL DEFAULT 1,
  plan_json mediumtext DEFAULT NULL,
  adopt_json text DEFAULT NULL,
  last_status varchar(255) NOT NULL DEFAULT 'Queued for preview',
  updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_connection (
  id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_user int unsigned NOT NULL,
  label varchar(80) NOT NULL,
  token_box mediumtext NOT NULL,
  active tinyint NOT NULL DEFAULT 1,
  revision bigint unsigned NOT NULL DEFAULT 1,
  KEY owner_user (owner_user)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_binding (
  connection_id int unsigned NOT NULL,
  soa_id int unsigned NOT NULL,
  owner_user int unsigned NOT NULL,
  cloudflare_zone char(32) NOT NULL,
  bound_group int unsigned NOT NULL,
  revision bigint unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (connection_id,soa_id),
  KEY soa_id (soa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_grant (
  connection_id int unsigned NOT NULL,
  soa_id int unsigned NOT NULL,
  grantee_user int unsigned NOT NULL,
  PRIMARY KEY (connection_id,soa_id,grantee_user),
  KEY grantee_zone (grantee_user,soa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_record (
  soa_id int unsigned NOT NULL,
  rr_id int unsigned NOT NULL,
  cloudflare_id char(32) NOT NULL,
  last_json mediumtext NOT NULL,
  PRIMARY KEY (soa_id, rr_id),
  UNIQUE KEY provider_record (soa_id, cloudflare_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_proxy (
  soa_id int unsigned NOT NULL,
  rr_id int unsigned NOT NULL,
  proxied tinyint NOT NULL,
  PRIMARY KEY (soa_id, rr_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cloudflare_sync_ttl (
  soa_id int unsigned NOT NULL,
  rr_id int unsigned NOT NULL,
  PRIMARY KEY (soa_id,rr_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
