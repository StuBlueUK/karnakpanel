-- 069: Directory passwords (HTTP Basic Auth for a folder).
-- dir_auth    = one protected folder per site (path is docroot-relative;
--               '/' protects the whole site). scripts/dir-auth.sh renders the
--               realm + context blocks into the vhost and owns the htpasswd
--               files; vhost-add.sh carries the managed block across renders.
-- dir_auth_users = the logins for one protected folder (SHA-256 crypt hashes,
--               never plaintext).
CREATE TABLE IF NOT EXISTS dir_auth (
  id INT AUTO_INCREMENT PRIMARY KEY,
  domain_id INT NOT NULL,
  path VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  label VARCHAR(80) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_dir (domain_id, path),
  CONSTRAINT fk_dir_auth_domain FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS dir_auth_users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  auth_id INT NOT NULL,
  username VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  pass_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_dir_user (auth_id, username),
  CONSTRAINT fk_dir_auth_user FOREIGN KEY (auth_id) REFERENCES dir_auth(id) ON DELETE CASCADE
);
