<?php

const TICKET_PRIORITIES = ['Low', 'Medium', 'High', 'Urgent'];
const TICKET_STATUSES   = ['Open', 'In Progress', 'Resolved', 'Closed'];

/** Resolved and Closed are the statuses that mean an agent is done with a ticket. */
function ticket_status_is_finished(string $status): bool
{
    return in_array($status, ['Resolved', 'Closed'], true);
}

/** Categories are managed in the database (Admin Settings -> Categories). */
function all_categories(): array
{
    return db()->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
}

function category_names(): array
{
    return array_column(all_categories(), 'name');
}

/** Whether the canned_responses table exists yet (migration 009). */
function canned_responses_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = table_exists('canned_responses');
    }
    return $result;
}

/** Canned responses are managed in the database (Admin Settings -> Responses). */
function all_canned_responses(): array
{
    if (!canned_responses_supported()) {
        return [];
    }
    return db()->query('SELECT id, title, body FROM canned_responses ORDER BY title')->fetchAll();
}

/**
 * Whether the ticket_assigned_groups table exists yet (migration 007).
 * Guards every ticket-assignment function below so a pending migration
 * degrades gracefully instead of crashing ticket submission, the ticket
 * queue, or a ticket's detail page.
 */
function ticket_assignments_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = table_exists('ticket_assigned_groups');
    }
    return $result;
}

/**
 * Seeds a newly submitted ticket's assignment from whichever groups are
 * configured (Admin Settings -> Categories) to handle its category.
 */
function assign_ticket_by_category(int $ticketId, string $category): void
{
    if (!ticket_assignments_supported()) {
        return;
    }

    $stmt = db()->prepare('SELECT id FROM categories WHERE name = ?');
    $stmt->execute([$category]);
    $categoryId = $stmt->fetchColumn();

    if ($categoryId === false) {
        return;
    }

    $stmt = db()->prepare('INSERT INTO ticket_assigned_groups (ticket_id, group_id) SELECT ?, group_id FROM group_categories WHERE category_id = ?');
    $stmt->execute([$ticketId, $categoryId]);
}

function assignable_groups(): array
{
    return db()->query('SELECT id, name FROM agent_groups ORDER BY name')->fetchAll();
}

/** Whether tickets.assigned_agent_id exists yet (migration 017). */
function ticket_assigned_agent_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = column_exists('tickets', 'assigned_agent_id');
    }
    return $result;
}

/** Active (non-disabled) agents, for the "Assigned Agent" picker. */
function active_agents(): array
{
    return db()->query('SELECT id, full_name FROM users WHERE disabled = 0 ORDER BY full_name')->fetchAll();
}

/** A ticket's single assigned agent (id + name), or null if unassigned or unsupported. */
function ticket_assigned_agent(int $ticketId): ?array
{
    if (!ticket_assigned_agent_supported()) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT u.id, u.full_name FROM tickets t
         JOIN users u ON u.id = t.assigned_agent_id
         WHERE t.id = ?'
    );
    $stmt->execute([$ticketId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Sets or clears a ticket's single assigned agent. $agentId null unassigns. */
function save_ticket_assigned_agent(int $ticketId, ?int $agentId): void
{
    if (!ticket_assigned_agent_supported()) {
        return;
    }
    db()->prepare('UPDATE tickets SET assigned_agent_id = ? WHERE id = ?')->execute([$agentId, $ticketId]);
}

function ticket_assigned_group_ids(int $ticketId): array
{
    if (!ticket_assignments_supported()) {
        return [];
    }
    $stmt = db()->prepare('SELECT group_id FROM ticket_assigned_groups WHERE ticket_id = ?');
    $stmt->execute([$ticketId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Whether a user can view a ticket: they're its assigned agent, they belong
 * to one of its assigned groups, or (for admins) always. Fails closed if the
 * assignment table isn't there yet (pending migration).
 */
function user_can_view_ticket(int $ticketId, int $userId): bool
{
    $agent = ticket_assigned_agent($ticketId);
    if ($agent && (int) $agent['id'] === $userId) {
        return true;
    }

    $groupIds = ticket_assigned_group_ids($ticketId);
    if (!$groupIds) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
    $stmt = db()->prepare("SELECT COUNT(*) FROM user_agent_groups WHERE user_id = ? AND group_id IN ({$placeholders})");
    $stmt->execute([$userId, ...$groupIds]);
    return (int) $stmt->fetchColumn() > 0;
}

/** Filters submitted group/category/user IDs down to ones that actually exist. */
function valid_ids_from_post(array $submitted, array $validRows): array
{
    $validIds = array_column($validRows, 'id');
    $ids = array_map('intval', $submitted);
    return array_values(array_intersect($ids, $validIds));
}

/** Replaces a ticket's full set of assigned groups with the given IDs. */
function save_ticket_assignments(int $ticketId, array $groupIds): void
{
    if (!ticket_assignments_supported()) {
        return;
    }

    $pdo = db();
    $pdo->prepare('DELETE FROM ticket_assigned_groups WHERE ticket_id = ?')->execute([$ticketId]);
    $stmt = $pdo->prepare('INSERT INTO ticket_assigned_groups (ticket_id, group_id) VALUES (?, ?)');
    foreach ($groupIds as $groupId) {
        $stmt->execute([$ticketId, $groupId]);
    }
}

/** Whether tickets.last_submitter_activity_at/viewed_at exist yet (migration 020). */
function ticket_activity_tracking_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = column_exists('tickets', 'last_submitter_activity_at');
    }
    return $result;
}

/**
 * Records that the submitter did something worth an agent's attention -- a
 * reply via the web link or an inbound email (a brand new ticket is already
 * covered by last_submitter_activity_at's own column default) -- so the
 * ticket shows a "New" indicator until an agent opens it. See
 * ticket_is_new(). A no-op if the tracking columns don't exist yet.
 */
function mark_ticket_submitter_activity(int $ticketId): void
{
    if (!ticket_activity_tracking_supported()) {
        return;
    }
    db()->prepare('UPDATE tickets SET last_submitter_activity_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$ticketId]);
}

/**
 * Clears a ticket's "New" indicator -- called whenever any agent opens the
 * ticket page. Shared across all agents rather than tracked per agent: once
 * anyone has looked, it's no longer "New" for anyone.
 */
function mark_ticket_viewed(int $ticketId): void
{
    if (!ticket_activity_tracking_supported()) {
        return;
    }
    db()->prepare('UPDATE tickets SET viewed_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$ticketId]);
}

/**
 * A database timestamp as a DateTimeImmutable in the site's timezone. The
 * connection is pinned to UTC (see db()), so a TIMESTAMP value is read as UTC
 * and converted -- strtotime()/date() alone would read it as the site's
 * timezone and show the wrong hour.
 */
function db_time(string $timestamp): DateTimeImmutable
{
    return (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()));
}

/** A database timestamp formatted for display, e.g. "Oct 23, 2026 1:24 PM", in the site's timezone. */
function format_db_time(string $timestamp): string
{
    return db_time($timestamp)->format('M j, Y g:i A');
}

/** Whether $ticket has submitter activity since it was last viewed by an agent. */
function ticket_is_new(array $ticket): bool
{
    if (empty($ticket['last_submitter_activity_at'])) {
        return false;
    }
    if (empty($ticket['viewed_at'])) {
        return true;
    }
    return db_time($ticket['last_submitter_activity_at'])->getTimestamp() > db_time($ticket['viewed_at'])->getTimestamp();
}

/** A hash of everything the ticket queue displays, so the queue page can tell cheaply whether it has changed (assets/js/queue-auto-refresh.js). */
function queue_fingerprint(array $tickets): string
{
    $parts = [];
    foreach ($tickets as $ticket) {
        $parts[] = implode('|', [
            $ticket['id'],
            $ticket['status'],
            $ticket['priority'],
            $ticket['last_activity_at'],
            $ticket['assigned_agent_name'] ?? '',
            $ticket['assigned_group_names'] ?? '',
            ticket_is_new($ticket) ? 1 : 0,
        ]);
    }
    return md5(implode("\n", $parts));
}

/** Whether tickets.created_by_user_id exists yet (migration 021). */
function ticket_created_by_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = column_exists('tickets', 'created_by_user_id');
    }
    return $result;
}

/**
 * The name of the agent who opened $ticket on the requester's behalf, or
 * null if the requester submitted it themselves (or the agent's account is
 * gone, or migration 021 hasn't run yet).
 */
function ticket_created_by_name(array $ticket): ?string
{
    if (empty($ticket['created_by_user_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT full_name FROM users WHERE id = ?');
    $stmt->execute([$ticket['created_by_user_id']]);
    $name = $stmt->fetchColumn();
    return $name === false ? null : (string) $name;
}

/** Whether tickets.public_token exists yet (migration 014). */
function ticket_public_tokens_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = column_exists('tickets', 'public_token');
    }
    return $result;
}

/**
 * The scheme+host+directory this app is being served from, e.g.
 * "https://helpdesk.example.com/trbltktsys" -- used to build absolute links
 * for emails, which (unlike in-page links) can't rely on a relative URL.
 */
function base_url(): string
{
    // The address set in config/config.php ('app' => ['url' => ...]) always wins. It is the only thing a
    // command-line run (bin/imap-poll.php, which has no browser request to read a host from) can use, and
    // it keeps a forged Host header from steering the links in password-reset and notification emails.
    $configured = configured_app_url();
    if ($configured !== null) {
        return $configured;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return $scheme . '://' . $host . $dir;
}

function ticket_public_link(string $publicToken): string
{
    return base_url() . '/ticket-status.php?token=' . $publicToken;
}

function ticket_staff_link(int $ticketId): string
{
    return base_url() . '/ticket.php?id=' . $ticketId;
}

/**
 * A stable Message-ID (RFC 5322 §3.6.4 format) shared by every email sent
 * about one ticket, so mail clients (Gmail included) thread them together.
 * The first email for a ticket sets this as its own Message-ID; every later
 * one references it via In-Reply-To/References -- see send_ticket_email().
 *
 * When the ticket has a public_token, a short fragment derived from it (see
 * ticket_reply_verification_fragment() -- never the token itself) is folded
 * into the local part. A reply-capable mail client always echoes the
 * parent's Message-ID back verbatim in its own In-Reply-To/References
 * header, so an inbound reply carrying the right ticket ID *and* the right
 * fragment could only have originated from a real email this app actually
 * sent about that exact ticket -- see bin/imap-poll.php, which requires
 * that match (plus a sender-address check) before accepting a reply as
 * genuine. The token itself is deliberately kept out of this header so it
 * never leaks into agent-facing copies of these emails.
 */
function ticket_thread_message_id(int $ticketId): string
{
    $host = parse_url(base_url(), PHP_URL_HOST) ?: 'localhost';
    $host = preg_replace('/[^A-Za-z0-9.-]/', '', $host) ?: 'localhost';

    $suffix = '';
    if (ticket_public_tokens_supported()) {
        $stmt = db()->prepare('SELECT public_token FROM tickets WHERE id = ?');
        $stmt->execute([$ticketId]);
        $token = $stmt->fetchColumn();
        if ($token) {
            $suffix = '-' . ticket_reply_verification_fragment($token);
        }
    }

    return '<ticket-' . $ticketId . $suffix . '@' . $host . '>';
}

/**
 * A short, one-way fragment derived from a ticket's public_token, folded
 * into its thread Message-ID (see ticket_thread_message_id()) to let an
 * inbound reply be verified as genuine without ever putting the token
 * itself in a header. Namespaced with a fixed prefix so this can't be
 * confused with (or trivially reversed into) the actual public reply-link
 * token.
 */
function ticket_reply_verification_fragment(string $publicToken): string
{
    return substr(hash('sha256', 'reply-verify:' . $publicToken), 0, 20);
}

/**
 * Who to notify about a ticket by email: its assigned agent alone, if one is
 * set and still active with an email address -- otherwise every active user
 * in its assigned groups, deduplicated. Once a ticket has an owner, group
 * mates no longer need to hear about every reply on it.
 */
function ticket_assigned_agent_emails(int $ticketId): array
{
    if (ticket_assigned_agent_supported()) {
        $stmt = db()->prepare(
            'SELECT u.email, u.full_name
             FROM tickets t
             JOIN users u ON u.id = t.assigned_agent_id
             WHERE t.id = ? AND u.disabled = 0 AND u.email IS NOT NULL AND u.email != ""'
        );
        $stmt->execute([$ticketId]);
        $agent = $stmt->fetch();
        if ($agent) {
            return [$agent];
        }
    }

    $groupIds = ticket_assigned_group_ids($ticketId);
    if (!$groupIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
    $stmt = db()->prepare(
        "SELECT DISTINCT u.email, u.full_name
         FROM users u
         JOIN user_agent_groups ug ON ug.user_id = u.id
         WHERE ug.group_id IN ({$placeholders}) AND u.disabled = 0 AND u.email IS NOT NULL AND u.email != ''"
    );
    $stmt->execute($groupIds);
    return $stmt->fetchAll();
}

/** Whether the ticket_comments table exists yet (migration 008). */
function ticket_comments_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = table_exists('ticket_comments');
    }
    return $result;
}

/**
 * A ticket's conversation thread in chronological order: agent responses
 * meant for the submitter, and internal notes meant only for other staff.
 */
function ticket_comments(int $ticketId): array
{
    if (!ticket_comments_supported()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT tc.id, tc.body, tc.is_internal, tc.created_at, u.full_name AS author_name
         FROM ticket_comments tc
         LEFT JOIN users u ON u.id = tc.user_id
         WHERE tc.ticket_id = ?
         ORDER BY tc.created_at ASC, tc.id ASC'
    );
    $stmt->execute([$ticketId]);
    return $stmt->fetchAll();
}

/** Whether the ticket_comment_attachments table exists yet (migration 019). */
function ticket_comment_attachments_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = table_exists('ticket_comment_attachments');
    }
    return $result;
}

/**
 * Every attachment on any comment in a ticket's thread, grouped by comment
 * id, in one query rather than one per comment. Currently only populated by
 * inbound mail (see includes/imap.php).
 *
 * @return array<int, array<int, array<string, mixed>>>
 */
function ticket_comment_attachments_by_ticket(int $ticketId): array
{
    if (!ticket_comment_attachments_supported() || !ticket_comments_supported()) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT a.* FROM ticket_comment_attachments a
         JOIN ticket_comments c ON c.id = a.comment_id
         WHERE c.ticket_id = ?
         ORDER BY a.id ASC'
    );
    $stmt->execute([$ticketId]);

    $byComment = [];
    foreach ($stmt->fetchAll() as $attachment) {
        $byComment[(int) $attachment['comment_id']][] = $attachment;
    }
    return $byComment;
}

/**
 * $userId is null for a comment posted by the submitter (via
 * ticket-status.php or an inbound email reply), who isn't a logged-in user.
 * Returns the new comment's id, or 0 if comments aren't supported yet.
 */
function add_ticket_comment(int $ticketId, ?int $userId, string $body, bool $isInternal): int
{
    if (!ticket_comments_supported()) {
        return 0;
    }
    $stmt = db()->prepare(
        'INSERT INTO ticket_comments (ticket_id, user_id, body, is_internal) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$ticketId, $userId, $body, $isInternal ? 1 : 0]);
    return (int) db()->lastInsertId();
}

/**
 * A ticket's conversation thread as the submitter is allowed to see it --
 * responses only, never internal notes. Filtered in SQL (not just at
 * render time) so internal-note content is never even loaded for this path.
 */
function ticket_public_comments(int $ticketId): array
{
    if (!ticket_comments_supported()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT tc.id, tc.body, tc.created_at, u.full_name AS author_name
         FROM ticket_comments tc
         LEFT JOIN users u ON u.id = tc.user_id
         WHERE tc.ticket_id = ? AND tc.is_internal = 0
         ORDER BY tc.created_at ASC, tc.id ASC'
    );
    $stmt->execute([$ticketId]);
    return $stmt->fetchAll();
}

const ATTACHMENT_MAX_BYTES = 5 * 1024 * 1024;
const ATTACHMENT_MIME_EXTENSIONS = [
    'image/png'  => 'png',
    'image/jpeg' => 'jpg',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
];



/** Whether the ticket_attachments table exists yet (migration 026). */
function ticket_attachments_supported(): bool
{
    static $result = null;
    if ($result === null) {
        $result = table_exists('ticket_attachments');
    }
    return $result;
}

/** Most images a new ticket can be created with: as many as a response, or one until migration 026 is applied. */
function ticket_image_max_files(): int
{
    return ticket_attachments_supported() ? COMMENT_ATTACHMENT_MAX_FILES : 1;
}

/**
 * Validates one uploaded image (PNG, JPEG, GIF or WEBP, 5 MB max) and moves it
 * into uploads/ under a random name. Returns path, filename, mimeType and size.
 * Throws InvalidArgumentException with a message safe to show the visitor.
 */
function store_ticket_image_upload(array $file): array
{
    $label = ($file['name'] ?? '') !== '' ? '"' . $file['name'] . '"' : 'An image';

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException("{$label} is too large for the server to accept.");
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }
    if ($file['size'] > ATTACHMENT_MAX_BYTES) {
        throw new InvalidArgumentException("{$label} is too large (" . (ATTACHMENT_MAX_BYTES / 1024 / 1024) . ' MB max).');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(ATTACHMENT_MIME_EXTENSIONS[$mime])) {
        throw new InvalidArgumentException("{$label} must be a PNG, JPEG, GIF, or WEBP image.");
    }

    $uploadDir = __DIR__ . '/../uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }

    $filename = bin2hex(random_bytes(16)) . '.' . ATTACHMENT_MIME_EXTENSIONS[$mime];
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $filename)) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }

    return [
        'path'     => 'uploads/' . $filename,
        'filename' => ($file['name'] ?? '') !== '' ? $file['name'] : $filename,
        'mimeType' => $mime,
        'size'     => (int) $file['size'],
    ];
}

/**
 * Validates and stores every image chosen on a new-ticket form (a multi-file
 * $_FILES entry). Stores all of them or none: a rejected image discards the
 * ones already stored and throws InvalidArgumentException.
 *
 * @return list<array{path:string,filename:string,mimeType:string,size:int}>
 */
function store_ticket_images(array $entry): array
{
    $uploads = uploaded_files($entry);
    $max = ticket_image_max_files();
    if (count($uploads) > $max) {
        throw new InvalidArgumentException($max === 1 ? 'Please attach one image at a time.' : "You can attach up to {$max} images.");
    }

    $stored = [];
    try {
        foreach ($uploads as $upload) {
            $stored[] = store_ticket_image_upload($upload);
        }
    } catch (InvalidArgumentException $e) {
        discard_comment_attachments($stored);
        throw $e;
    }
    return $stored;
}

/** Records stored images against a new ticket. Before migration 026 there is no table: the first image goes in tickets.attachment_path instead (see the INSERT in submit-ticket.php and create-ticket.php). */
function add_ticket_images(int $ticketId, array $stored): void
{
    if (!$stored || !ticket_attachments_supported()) {
        return;
    }
    $stmt = db()->prepare(
        'INSERT INTO ticket_attachments (ticket_id, path, original_filename, mime_type, size) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($stored as $image) {
        $stmt->execute([$ticketId, $image['path'], $image['filename'], $image['mimeType'], $image['size']]);
    }
}

/**
 * Every image attached to a ticket at creation. Until migration 026 is applied
 * that is the single screenshot in tickets.attachment_path; after it, the rows
 * in ticket_attachments (migration 026 moves the old screenshots there).
 *
 * @return list<array{path:string,filename:string}>
 */
function ticket_images(array $ticket): array
{
    $images = [];
    if (!ticket_attachments_supported()) {
        if (!empty($ticket['attachment_path'])) {
            $images[] = ['path' => $ticket['attachment_path'], 'filename' => basename($ticket['attachment_path'])];
        }
    } else {
        $stmt = db()->prepare('SELECT path, original_filename FROM ticket_attachments WHERE ticket_id = ? ORDER BY id ASC');
        $stmt->execute([(int) $ticket['id']]);
        foreach ($stmt->fetchAll() as $row) {
            $images[] = ['path' => $row['path'], 'filename' => $row['original_filename'] ?: basename($row['path'])];
        }
    }
    return $images;
}

/**
 * Errors for any ticket field longer than its database column. Without this a
 * too-long value reaches the INSERT, MySQL rejects it ("Data too long"), and
 * the visitor gets a bare 500 instead of a message. Lengths mirror schema.sql
 * (tickets.subject VARCHAR(200), requester name 100, email 150, description
 * TEXT = 65,535 bytes); VARCHARs count characters, TEXT counts bytes.
 */
function ticket_field_length_errors(string $name, string $email, string $subject, string $description): array
{
    $errors = [];
    if (mb_strlen($name) > 100) {
        $errors[] = 'The name is too long (100 characters max).';
    }
    if (mb_strlen($email) > 150) {
        $errors[] = 'The email address is too long (150 characters max).';
    }
    if (mb_strlen($subject) > 200) {
        $errors[] = 'The subject is too long (200 characters max).';
    }
    if (strlen($description) > 65535) {
        $errors[] = 'The description is too long (about 65,000 characters max).';
    }
    return $errors;
}

// Files attached to a ticket comment -- by an agent on the ticket page, or by
// a submitter's emailed reply (includes/imap.php uses the same limits).
const COMMENT_ATTACHMENT_MAX_BYTES = 15 * 1024 * 1024;
const COMMENT_ATTACHMENT_MAX_FILES = 5;
const COMMENT_ATTACHMENT_MIME_EXTENSIONS = [
    'image/png'  => 'png',
    'image/jpeg' => 'jpg',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
    'application/pdf' => 'pdf',
    'text/plain' => 'txt',
    'text/csv'   => 'csv',
    'application/zip' => 'zip',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.ms-powerpoint' => 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
];

/**
 * Flattens a multi-file $_FILES entry (name[], tmp_name[], ...) into a list
 * of ordinary single-file entries, dropping the empty slot a form submits
 * when no file was chosen.
 */
function uploaded_files(array $entry): array
{
    if (!isset($entry['name']) || !is_array($entry['name'])) {
        return [];
    }

    $files = [];
    foreach (array_keys($entry['name']) as $i) {
        if (($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = [
            'name'     => $entry['name'][$i],
            'tmp_name' => $entry['tmp_name'][$i],
            'error'    => $entry['error'][$i],
            'size'     => $entry['size'][$i],
        ];
    }
    return $files;
}

/**
 * Validates one uploaded file against the allow-list and size cap and moves
 * it into uploads/ under a random name. Returns the same shape as the IMAP
 * path stores in ticket_comment_attachments. Throws InvalidArgumentException
 * (with a message safe to show the agent) if it's rejected.
 */
function store_comment_attachment_upload(array $file): array
{
    $label = $file['name'] !== '' ? '"' . $file['name'] . '"' : 'A file';

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException("{$label} is too large for the server to accept.");
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }
    if ($file['size'] > COMMENT_ATTACHMENT_MAX_BYTES) {
        throw new InvalidArgumentException("{$label} is too large (" . (COMMENT_ATTACHMENT_MAX_BYTES / 1024 / 1024) . ' MB max).');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
    $extension = COMMENT_ATTACHMENT_MIME_EXTENSIONS[$mime] ?? null;

    // Word/Excel/PowerPoint files are zip or old OLE containers that file
    // detection often can't tell from a plain archive or generic binary --
    // trust the name's extension for those, so they keep one Word can open.
    $clientExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $officeExtensions = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];
    $genericContainers = ['application/zip', 'application/octet-stream', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'];
    if (in_array($clientExtension, $officeExtensions, true) && ($extension === null || $mime === 'application/zip') && in_array($mime, $genericContainers, true)) {
        $extension = $clientExtension;
    }

    if ($extension === null) {
        throw new InvalidArgumentException("{$label} isn't an allowed file type (images, PDF, Word/Excel/PowerPoint, text, CSV, or ZIP).");
    }

    $uploadDir = __DIR__ . '/../uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }

    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $storedName)) {
        throw new InvalidArgumentException("{$label} failed to upload. Please try again.");
    }

    return [
        'path'     => 'uploads/' . $storedName,
        'filename' => $file['name'] !== '' ? $file['name'] : $storedName,
        'mimeType' => $mime,
        'size'     => (int) $file['size'],
    ];
}

/** Deletes files from store_comment_attachment_upload() that ended up not being attached to anything. */
function discard_comment_attachments(array $stored): void
{
    foreach ($stored as $attachment) {
        @unlink(__DIR__ . '/../' . $attachment['path']);
    }
}

/** Records already-stored files against a comment. Discards them instead if there's nowhere to record them yet (pending migration). */
function add_comment_attachments(int $commentId, array $stored): void
{
    if ($commentId === 0 || !ticket_comment_attachments_supported()) {
        discard_comment_attachments($stored);
        return;
    }
    $stmt = db()->prepare(
        'INSERT INTO ticket_comment_attachments (comment_id, path, original_filename, mime_type, size) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($stored as $attachment) {
        $stmt->execute([$commentId, $attachment['path'], $attachment['filename'], $attachment['mimeType'], $attachment['size']]);
    }
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * An asset's path with ?v=<last-modified time> appended, so a changed
 * stylesheet or script isn't masked by a browser's cached copy after a deploy.
 */
function asset_url(string $path): string
{
    return $path . '?v=' . (int) @filemtime(__DIR__ . '/../' . $path);
}

/** The site name from config/config.php (chosen at install), or "Helpdesk" -- the default Admin Settings -> Theme can override. */
/** The public address of the helpdesk from config/config.php, without a trailing slash, or null when none is set. */
function configured_app_url(): ?string
{
    static $url = false;
    if ($url === false) {
        $path = __DIR__ . '/../config/config.php';
        $config = file_exists($path) ? require $path : [];
        $value = rtrim(trim((string) ($config['app']['url'] ?? '')), '/');
        $url = preg_match('#^https?://[^\s/]+(/\S*)?$#i', $value) ? $value : null;
    }
    return $url;
}

function configured_app_name(): string
{
    static $config = null;
    if ($config === null) {
        $path = __DIR__ . '/../config/config.php';
        $config = file_exists($path) ? require $path : [];
    }
    return $config['app']['name'] ?? 'Helpdesk';
}

/** The site name an admin set in Admin Settings -> Theme, else the configured one. */
function app_name(): string
{
    return theme_settings()['site_name'] ?? configured_app_name();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

function flash(string $key, ?string $message = null)
{
    if ($message !== null) {
        $_SESSION['flash'][$key] = $message;
        return;
    }

    $value = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $value;
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'Open'        => 'text-bg-primary',
        'In Progress' => 'text-bg-warning',
        'Resolved'    => 'text-bg-success',
        'Closed'      => 'text-bg-secondary',
        default       => 'text-bg-secondary',
    };
}

function priority_badge_class(string $priority): string
{
    return match ($priority) {
        'Low'    => 'text-bg-light',
        'Medium' => 'text-bg-info',
        'High'   => 'text-bg-warning',
        'Urgent' => 'text-bg-danger',
        default  => 'text-bg-light',
    };
}
