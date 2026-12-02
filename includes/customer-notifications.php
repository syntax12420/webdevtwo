<?php
/** Render persisted, account-scoped notifications for an authenticated customer. */
function render_customer_notifications(array $user): void {
    if (($user['role'] ?? '') !== 'customer' || empty($user['id'])) return;
    try {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT id,title,message,target_type,target_id,target_ref,is_read,created_at FROM customer_notifications WHERE user_id=? ORDER BY is_read ASC,created_at DESC,id DESC LIMIT 12');
        $stmt->execute([(int)$user['id']]);
        $rows = $stmt->fetchAll();
        $count = 0;
        foreach ($rows as $row) if (!(int)$row['is_read']) $count++;
    } catch (Throwable $ex) {
        $rows = []; $count = 0;
    }
    ?>
    <details class="customer-notifications">
      <summary aria-label="Notifications"><span aria-hidden="true">🔔</span> Notifications<?php if ($count > 0): ?> <span class="notification-count"><?= (int)$count ?></span><?php endif; ?></summary>
      <div class="notification-popover" role="region" aria-label="Your notifications">
        <?php if (!$rows): ?><p class="muted-note">No notifications yet.</p><?php else: foreach ($rows as $row): ?>
          <a class="notification-entry <?= !(int)$row['is_read'] ? 'unread' : '' ?>" href="notification-open.php?id=<?= (int)$row['id'] ?>">
            <strong><?= e($row['title']) ?></strong><span><?= e($row['message']) ?></span><time><?= e($row['created_at']) ?></time>
          </a>
        <?php endforeach; endif; ?>
      </div>
    </details>
    <?php
}
