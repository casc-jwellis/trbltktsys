<?php
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/mail.php';

$errors = [];
$old = [
    'requester_name'  => '',
    'requester_email' => '',
    'requester_phone' => '',
    'subject'         => '',
    'description'     => '',
    'category'        => '',
    'priority'        => 'Medium',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $errors[] = 'Your session expired. Please try again.';
    }

    foreach (array_keys($old) as $field) {
        $old[$field] = trim((string) ($_POST[$field] ?? ''));
    }

    if ($old['requester_name'] === '') {
        $errors[] = 'Please enter your name.';
    }
    if (!filter_var($old['requester_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if ($old['requester_phone'] === '') {
        $errors[] = 'Please enter a phone number.';
    } elseif (strlen($old['requester_phone']) > 30) {
        $errors[] = 'Phone number is too long (30 characters max).';
    }
    if ($old['subject'] === '') {
        $errors[] = 'Please enter a subject.';
    }
    if ($old['description'] === '') {
        $errors[] = 'Please describe the issue.';
    }
    if ($old['category'] === '') {
        $errors[] = 'Please select a help category.';
    } elseif (!in_array($old['category'], category_names(), true)) {
        $errors[] = 'Please choose a valid category.';
    }
    if (!in_array($old['priority'], TICKET_PRIORITIES, true)) {
        $errors[] = 'Please choose a valid priority.';
    }
    array_push($errors, ...ticket_field_length_errors($old['requester_name'], $old['requester_email'], $old['subject'], $old['description']));

    $storedImages = [];
    if (!$errors) {
        try {
            $storedImages = store_ticket_images($_FILES['screenshots'] ?? []);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if (!$errors) {
        $phone = $old['requester_phone'] !== '' ? $old['requester_phone'] : null;

        db()->beginTransaction();

        $stmt = db()->prepare(
            'INSERT INTO requesters (email, name, phone) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), phone = COALESCE(VALUES(phone), phone)'
        );
        $stmt->execute([$old['requester_email'], $old['requester_name'], $phone]);

        $ticketValues = [
            $old['requester_name'],
            $old['requester_email'],
            $old['subject'],
            $old['description'],
            $old['category'],
            $old['priority'],
            'Open',
        ];
        $ticketSql = 'INSERT INTO tickets (requester_name, requester_email, subject, description, category, priority, status';

        // Until migration 026 is applied there is no ticket_attachments table, and a ticket holds one image in this column.
        if (!ticket_attachments_supported()) {
            $ticketSql .= ', attachment_path';
            $ticketValues[] = $storedImages[0]['path'] ?? null;
        }

        // Column may not exist yet on a database with pending migrations --
        // degrade gracefully rather than fail the whole ticket submission.
        $publicToken = null;
        if (ticket_public_tokens_supported()) {
            $publicToken = bin2hex(random_bytes(32));
            $ticketSql .= ', public_token';
            $ticketValues[] = $publicToken;
        }

        $stmt = db()->prepare($ticketSql . ') VALUES (' . implode(', ', array_fill(0, count($ticketValues), '?')) . ')');
        $stmt->execute($ticketValues);
        $newTicketId = (int) db()->lastInsertId();
        add_ticket_images($newTicketId, $storedImages);

        assign_ticket_by_category($newTicketId, $old['category']);

        db()->commit();

        if ($publicToken !== null) {
            try {
                send_ticket_confirmation_email([
                    'id'              => $newTicketId,
                    'subject'         => $old['subject'],
                    'requester_name'  => $old['requester_name'],
                    'requester_email' => $old['requester_email'],
                    'public_token'    => $publicToken,
                ]);
            } catch (Throwable $e) {
                // Don't let a mail failure block ticket creation -- the ticket
                // itself is already committed. Just leave a trail for an admin.
                error_log('Failed to send ticket confirmation email for ticket #' . $newTicketId . ': ' . $e->getMessage());
            }
        }

        send_new_ticket_notification($newTicketId, $old['subject'], $old['priority']);

        header('Location: ticket-submitted.php?id=' . $newTicketId);
        exit;
    }
}

$pageTitle = 'Submit a Ticket';
require __DIR__ . '/includes/header.php';
?>

<div class="form-shell">
    <div class="mb-4">
        <h1 class="h3">Submit a Ticket</h1>
        <p class="text-body-secondary mb-2">Let us know what's going on. No account required.</p>
        <p class="small text-body-secondary mb-0"><span class="required-key"></span>Required</p>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger">
            <ul class="mb-0">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body p-4">
            <form method="post" enctype="multipart/form-data" novalidate data-loading-text="Submitting...">
                <?= csrf_field() ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="requester_name">Your Name</label>
                        <input class="form-control" id="requester_name" name="requester_name" required maxlength="100" value="<?= e($old['requester_name']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label required" for="requester_email">Email Address</label>
                        <input type="email" class="form-control" id="requester_email" name="requester_email" required maxlength="150" value="<?= e($old['requester_email']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label required" for="requester_phone">Phone</label>
                        <input class="form-control" id="requester_phone" name="requester_phone" required maxlength="30" value="<?= e($old['requester_phone']) ?>">
                    </div>
                    <div class="w-100"></div>
                    <div class="col-md-6">
                        <label class="form-label required" for="category">Category</label>
                        <select class="form-select" id="category" name="category" required>
                            <?php // A placeholder only -- not a real category, and disabled so it can't be re-picked once a category is chosen. ?>
                            <option value="" disabled <?= $old['category'] === '' ? 'selected' : '' ?>>Select a Help Category</option>
                            <?php foreach (category_names() as $category): ?>
                                <option value="<?= e($category) ?>" <?= $old['category'] === $category ? 'selected' : '' ?>><?= e($category) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label required" for="priority">Priority</label>
                        <select class="form-select" id="priority" name="priority">
                            <?php foreach (TICKET_PRIORITIES as $priority): ?>
                                <option value="<?= e($priority) ?>" <?= $old['priority'] === $priority ? 'selected' : '' ?>><?= e($priority) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label required" for="subject">Subject</label>
                        <input class="form-control" id="subject" name="subject" required maxlength="200" value="<?= e($old['subject']) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label required" for="description">Describe the Issue</label>
                        <textarea class="form-control" id="description" name="description" rows="5" required><?= e($old['description']) ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="screenshot"><?= ticket_image_max_files() > 1 ? 'Screenshots' : 'Screenshot' ?> (optional)</label>
                        <input type="file" class="form-control" id="screenshot" name="screenshots[]" accept="image/png,image/jpeg,image/gif,image/webp"<?= ticket_image_max_files() > 1 ? ' multiple' : '' ?> data-paste-image data-max-bytes="<?= ATTACHMENT_MAX_BYTES ?>" data-max-files="<?= ticket_image_max_files() ?>">
                        <div class="form-text"><?= ticket_image_max_files() > 1 ? 'Up to ' . ticket_image_max_files() . ' images, ' : '' ?>PNG, JPEG, GIF, or WEBP. <?= ATTACHMENT_MAX_BYTES / 1024 / 1024 ?> MB<?= ticket_image_max_files() > 1 ? ' each' : ' max' ?>. You can also paste an image (Ctrl+V) anywhere in this form.</div>
                    </div>
                </div>
                <div class="d-grid mt-4">
                    <button type="submit" class="btn btn-primary btn-lg">Submit Ticket</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
