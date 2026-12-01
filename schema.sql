CREATE TABLE users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name     VARCHAR(100) NOT NULL,
    email         VARCHAR(150) NULL,
    phone         VARCHAR(30) NULL,
    is_admin      TINYINT(1) NOT NULL DEFAULT 0,
    disabled      TINYINT(1) NOT NULL DEFAULT 0,
    theme         VARCHAR(10) NULL,
    must_reset_password TINYINT(1) NOT NULL DEFAULT 0,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE agent_groups (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(60) NOT NULL UNIQUE,
    description VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_agent_groups (
    user_id  INT UNSIGNED NOT NULL,
    group_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, group_id),
    CONSTRAINT fk_user_agent_groups_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_agent_groups_group FOREIGN KEY (group_id) REFERENCES agent_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE categories (
    id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO categories (name) VALUES ('General'), ('Hardware'), ('Software'), ('Network'), ('Account Access'), ('Other');

CREATE TABLE group_categories (
    group_id    INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (group_id, category_id),
    CONSTRAINT fk_group_categories_group FOREIGN KEY (group_id) REFERENCES agent_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_group_categories_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE requesters (
    email      VARCHAR(150) NOT NULL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    phone      VARCHAR(30) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tickets (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    requester_name   VARCHAR(100) NOT NULL,
    requester_email  VARCHAR(150) NOT NULL,
    subject          VARCHAR(200) NOT NULL,
    description      TEXT NOT NULL,
    category         VARCHAR(50) NOT NULL DEFAULT 'General',
    priority         VARCHAR(10) NOT NULL DEFAULT 'Medium',
    status           VARCHAR(20) NOT NULL DEFAULT 'Open',
    -- A single agent this ticket is assigned to, on top of the group
    -- assignment below. When set, notifications go only to this agent
    -- instead of every member of the assigned groups (see
    -- ticket_assigned_agent_emails() in includes/functions.php).
    assigned_agent_id INT UNSIGNED NULL,
    -- The agent who opened this ticket on the requester's behalf
    -- (create-ticket.php); NULL when the requester submitted it themselves.
    created_by_user_id INT UNSIGNED NULL,
    -- Lets a submitter view status/responses and post replies without
    -- logging in (see ticket-status.php). Set once at submission time.
    public_token     CHAR(64) NULL UNIQUE,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- Powers a shared "New" indicator (see ticket_is_new() in
    -- includes/functions.php): last_submitter_activity_at is bumped on
    -- creation and on any submitter reply (web or email); viewed_at is
    -- bumped whenever any agent opens the ticket page.
    last_submitter_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    viewed_at        TIMESTAMP NULL DEFAULT NULL,
    CONSTRAINT fk_tickets_requester FOREIGN KEY (requester_email) REFERENCES requesters(email) ON UPDATE CASCADE,
    CONSTRAINT fk_tickets_category FOREIGN KEY (category) REFERENCES categories(name) ON UPDATE CASCADE,
    CONSTRAINT fk_tickets_assigned_agent FOREIGN KEY (assigned_agent_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_tickets_status ON tickets(status);
CREATE INDEX idx_tickets_category ON tickets(category);
CREATE INDEX idx_tickets_assigned_agent ON tickets(assigned_agent_id);

-- Who a ticket is currently assigned to. Seeded from group_categories for
-- the ticket's category when it's submitted, and freely editable afterward
-- by helpdesk agents (a ticket can be assigned to any number of groups).
CREATE TABLE ticket_assigned_groups (
    ticket_id INT UNSIGNED NOT NULL,
    group_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (ticket_id, group_id),
    CONSTRAINT fk_ticket_assigned_groups_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_assigned_groups_group FOREIGN KEY (group_id) REFERENCES agent_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The ticket conversation: agent responses meant for the submitter, and
-- internal notes meant only for other staff. Replaces the old single
-- tickets.internal_notes field with a proper chronological thread.
CREATE TABLE ticket_comments (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    body        TEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticket_comments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_ticket_comments_ticket ON ticket_comments(ticket_id);

-- Files attached to a ticket comment -- currently only populated by inbound
-- mail (bin/imap-poll.php), which can carry any number of attachments per
-- reply, unlike the images attached to a ticket at submission time
-- (ticket_attachments, below).
CREATE TABLE ticket_comment_attachments (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    comment_id        INT UNSIGNED NOT NULL,
    path              VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NULL,
    mime_type         VARCHAR(100) NULL,
    size              INT UNSIGNED NOT NULL DEFAULT 0,
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticket_comment_attachments_comment FOREIGN KEY (comment_id) REFERENCES ticket_comments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_ticket_comment_attachments_comment ON ticket_comment_attachments(comment_id);

-- Images attached to a ticket when it is created, up to five per ticket, like a response.
CREATE TABLE ticket_attachments (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id         INT UNSIGNED NOT NULL,
    path              VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NULL,
    mime_type         VARCHAR(100) NULL,
    size              INT UNSIGNED NOT NULL DEFAULT 0,
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ticket_attachments_ticket (ticket_id),
    CONSTRAINT fk_ticket_attachments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Pre-written text agents can drop into a ticket response (Admin Settings -> Responses).
CREATE TABLE canned_responses (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(100) NOT NULL,
    body       TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- SMTP settings (Admin Settings -> Email) used to send mail via lib/tehsmtp.
-- Single settings row, always id 1.
CREATE TABLE smtp_settings (
    id          TINYINT UNSIGNED PRIMARY KEY,
    host        VARCHAR(150) NOT NULL DEFAULT '',
    port        SMALLINT UNSIGNED NOT NULL DEFAULT 587,
    encryption  VARCHAR(10) NOT NULL DEFAULT 'tls',
    username    VARCHAR(150) NULL,
    password    VARCHAR(255) NULL,
    from_email  VARCHAR(150) NULL,
    from_name   VARCHAR(100) NULL,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO smtp_settings (id) VALUES (1);

-- Inbound mail settings (Admin Settings -> Email), used by bin/imap-poll.php
-- to pull submitter replies in over IMAP via the vendored lib/tehimap client.
-- Single settings row, always id 1, mirroring smtp_settings.
CREATE TABLE imap_settings (
    id                 TINYINT UNSIGNED PRIMARY KEY,
    enabled            TINYINT(1) NOT NULL DEFAULT 0,
    host               VARCHAR(150) NOT NULL DEFAULT '',
    port               SMALLINT UNSIGNED NOT NULL DEFAULT 993,
    encryption         VARCHAR(10) NOT NULL DEFAULT 'ssl',
    username           VARCHAR(150) NULL,
    password           VARCHAR(255) NULL,
    mailbox            VARCHAR(150) NOT NULL DEFAULT 'INBOX',
    processed_mailbox  VARCHAR(150) NOT NULL DEFAULT 'Processed',
    unmatched_mailbox  VARCHAR(150) NOT NULL DEFAULT 'Unmatched',
    updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO imap_settings (id) VALUES (1);

-- Site name and theme color (Admin Settings -> Theme). Single settings row,
-- always id 1, mirroring smtp_settings. A NULL site_name means "use the name
-- from config/config.php"; color is a key of THEME_PRESETS in includes/theme.php.
CREATE TABLE theme_settings (
    id          TINYINT UNSIGNED PRIMARY KEY,
    site_name   VARCHAR(100) NULL,
    color       VARCHAR(20) NOT NULL DEFAULT 'institution',
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO theme_settings (id) VALUES (1);

-- "Sign in with Google" settings (Admin Settings -> Sign-in). Single settings
-- row, always id 1, mirroring smtp_settings. The client ID is not a secret.
-- allowed_domain is the only email domain (and Google Workspace domain) whose
-- accounts may sign in this way.
CREATE TABLE google_signin_settings (
    id              TINYINT UNSIGNED PRIMARY KEY,
    enabled         TINYINT(1) NOT NULL DEFAULT 0,
    client_id       VARCHAR(150) NOT NULL DEFAULT '',
    allowed_domain  VARCHAR(100) NOT NULL DEFAULT 'carlalbert.edu',
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO google_signin_settings (id) VALUES (1);

-- The one-time links behind "Forgot password" on the login page. Only a hash
-- of each link's secret is kept (so a copy of this table can't be used to reset
-- anyone's password), a link is good for one hour and one use, and asking again
-- replaces the earlier link. Times are stored in UTC.
CREATE TABLE password_resets (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NOT NULL,
    token_hash    CHAR(64) NOT NULL UNIQUE,
    created_at    DATETIME NOT NULL,
    expires_at    DATETIME NOT NULL,
    requested_ip  VARCHAR(45) NOT NULL DEFAULT '',
    KEY idx_password_resets_user (user_id),
    KEY idx_password_resets_ip (requested_ip, created_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
