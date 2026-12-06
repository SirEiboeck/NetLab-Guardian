PRAGMA foreign_keys = ON;

CREATE TABLE device (
    id INTEGER PRIMARY KEY,
    hostname TEXT,
    device_type TEXT NOT NULL,
    model TEXT,
    serial_number TEXT UNIQUE,
    firmware TEXT,
    license_name TEXT,
    license_type TEXT,
    license_state TEXT,
    license_validity TEXT,
    software_feature_set TEXT,
    discovered_hostname TEXT,
    os_family TEXT,
    uptime TEXT,
    software_image TEXT,
    last_discovered_at TEXT,
    management_ip TEXT,
    management_port INTEGER NOT NULL DEFAULT 23 CHECK (management_port BETWEEN 1 AND 65535),
    rack_position TEXT,
    notes TEXT,
    first_seen TEXT NOT NULL DEFAULT (datetime('now')),
    removed_at TEXT,
    last_checked_at TEXT,
    last_command_log TEXT,
    last_command_log_at TEXT,
    last_enable_secret_id INTEGER,
    last_authentication_method TEXT,
    check_excluded INTEGER NOT NULL DEFAULT 0 CHECK (check_excluded IN (0, 1)),
    CHECK (removed_at IS NULL OR removed_at >= first_seen)
);

CREATE TABLE issue (
    id INTEGER PRIMARY KEY,
    device_id INTEGER NOT NULL,
    type TEXT NOT NULL,
    description TEXT NOT NULL,
    source_key TEXT,
    detected_at TEXT NOT NULL DEFAULT (datetime('now')),
    last_seen_at TEXT,
    resolved_at TEXT,
    FOREIGN KEY (device_id) REFERENCES device(id) ON DELETE RESTRICT,
    CHECK (resolved_at IS NULL OR resolved_at >= detected_at)
);

CREATE TABLE credential (
    id INTEGER PRIMARY KEY,
    username TEXT NOT NULL,
    pwd TEXT NOT NULL
);

CREATE TABLE enable_secret (
    id INTEGER PRIMARY KEY,
    secret TEXT NOT NULL UNIQUE
);

CREATE TABLE device_credential (
    device_id INTEGER NOT NULL,
    credential_id INTEGER NOT NULL,
    PRIMARY KEY (device_id, credential_id),
    FOREIGN KEY (device_id) REFERENCES device(id) ON DELETE CASCADE,
    FOREIGN KEY (credential_id) REFERENCES credential(id) ON DELETE CASCADE
);

CREATE TABLE recipient (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1))
);

-- Legacy-Tabelle für bestehende Schnittstellen; keine Quelle der Scanbefehle mehr.
CREATE TABLE command (
    command TEXT PRIMARY KEY
);

CREATE TABLE IF NOT EXISTS site_user (
    username TEXT PRIMARY KEY,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('admin', 'viewer'))
);

CREATE INDEX idx_issue_device_id ON issue(device_id);
CREATE INDEX idx_issue_open ON issue(resolved_at);
CREATE INDEX idx_device_credential_credential_id ON device_credential(credential_id);
CREATE INDEX idx_device_rack ON device(rack_position);
CREATE INDEX idx_device_management_ip ON device(management_ip);

CREATE UNIQUE INDEX idx_issue_open_source_key ON issue(device_id, source_key)
    WHERE source_key IS NOT NULL AND resolved_at IS NULL;
