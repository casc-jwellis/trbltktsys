-- Images attached to a ticket when it is created (the public form and the agent
-- "New ticket" window), up to five per ticket, like a response. Moves every
-- existing single screenshot (tickets.attachment_path) into the new table, then
-- removes that column.
-- Safe to run against a database created before this change. If it stops part-way, running it again finishes the job.
-- (Skip this file entirely on a brand-new database -- schema.sql already includes it.)

CREATE TABLE IF NOT EXISTS ticket_attachments (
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

INSERT INTO ticket_attachments (ticket_id, path, original_filename, mime_type, created_at)
SELECT t.id, t.attachment_path, SUBSTRING_INDEX(t.attachment_path, '/', -1),
       CASE LOWER(SUBSTRING_INDEX(t.attachment_path, '.', -1))
            WHEN 'png' THEN 'image/png' WHEN 'jpg' THEN 'image/jpeg' WHEN 'jpeg' THEN 'image/jpeg'
            WHEN 'gif' THEN 'image/gif' WHEN 'webp' THEN 'image/webp' ELSE NULL END,
       t.created_at
FROM tickets t
WHERE t.attachment_path IS NOT NULL AND t.attachment_path <> ''
  AND NOT EXISTS (SELECT 1 FROM ticket_attachments a WHERE a.ticket_id = t.id AND a.path = t.attachment_path);

ALTER TABLE tickets DROP COLUMN attachment_path;
