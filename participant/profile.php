<?php
require_once __DIR__ . '/../includes/bootstrap.php';

requireRole('participant');

$uid = currentUserId();
$pdo = getPDO();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf($_POST['csrf'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $email = trim((string)($_POST['email'] ?? ''));

        if (($problem = emailProblem($email)) !== null) {
            setFlash('error', $problem);
        } else {
            try {
                $pdo->prepare('UPDATE users SET email = ? WHERE user_id = ?')
                    ->execute([$email, $uid]);
                setFlash('success', 'Profile updated.');
            } catch (PDOException $e) {
                if (isDuplicateKeyError($e)) {
                    setFlash('error', 'That email address is already in use.');
                } else {
                    error_log('[EcoTrack profile] ' . $e->getMessage());
                    setFlash('error', 'Could not update your profile right now.');
                }
            }
        }
    } elseif ($action === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        $stmt = $pdo->prepare('SELECT password FROM users WHERE user_id = ?');
        $stmt->execute([$uid]);
        $hash = (string)$stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            setFlash('error', 'Your current password is not correct.');
        } elseif (($problem = passwordProblem($new)) !== null) {
            setFlash('error', $problem);
        } elseif ($new !== $confirm) {
            setFlash('error', 'New passwords do not match.');
        } else {
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password = ? WHERE user_id = ?')->execute([$newHash, $uid]);
            // Keeps this session signed in; any other session using the old
            // password is logged out on its next request.
            rememberPasswordChange($newHash);
            setFlash('success', 'Password changed. Any other devices signed in to your account have been logged out.');
        }
    } elseif ($action === 'update_avatar') {
        if (empty($_FILES['avatar']['name'])
            || ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            setFlash('error', 'Choose an image to upload.');
        } else {
            $stored = handleFileUpload($_FILES['avatar'], 'avatars');

            if ($stored === null) {
                setFlash('error', 'That file could not be used. Use a JPG, PNG, GIF or WebP under 5 MB.');
            } else {
                $previous = $pdo->prepare('SELECT avatar FROM users WHERE user_id = ?');
                $previous->execute([$uid]);
                $oldAvatar = (string)$previous->fetchColumn();

                $pdo->prepare('UPDATE users SET avatar = ? WHERE user_id = ?')
                    ->execute([$stored, $uid]);

                // Remove the replaced file so the folder does not grow forever.
                deleteUpload('avatars', $oldAvatar);

                setFlash('success', 'Profile picture updated.');
            }
        }
    }

    redirectToSelf();
}

$flash = takeFlash();

$user           = getUserById($uid);
$badges         = getUserBadges($uid);
$impact         = getEcoImpactSummary($uid);
$co2Data        = getCO2Savings($uid);
$history        = getUserActivityLog($uid, 1, 50);
$challengeStats = getUserChallengeStats($uid);

$badgeStats     = getBadgeStats($uid);
$nextBadge      = closestLockedBadge($badges, $badgeStats);
$earnedBadges   = count(array_filter($badges, static fn(array $badge): bool => !empty($badge['earned'])));
$username       = (string)$user['username'];
// Spelled out so a form sent after "Edit account" does not carry #account with
// it, which would scroll past the message saying whether the change was saved.
$profileUrl     = BASE_URL . '/participant/profile.php';

$pageTitle   = 'Profile';
$needsCharts = true;
$pageScripts = ['charts.js'];
require_once __DIR__ . '/../layout/header.php';
?>

<div class="container page-shell profile-page">
  <?php renderFlash($flash); ?>

  <section class="card profile-summary" aria-labelledby="profileName">
    <div class="profile-summary__identity">
      <div class="profile-avatar">
        <?php if (!empty($user['avatar'])): ?>
          <img src="<?= sanitise(avatarUrl($user['avatar'])) ?>" alt="" width="80" height="80">
        <?php else: ?>
          <span aria-hidden="true"><?= sanitise(mb_strtoupper(mb_substr($username, 0, 1))) ?></span>
        <?php endif; ?>
      </div>
      <div class="profile-summary__text">
        <h1 class="profile-summary__name" id="profileName"><?= sanitise($username) ?></h1>
        <p class="profile-summary__meta">Member since <?= sanitise(date('F Y', strtotime((string)$user['created_at']))) ?></p>
        <?php if ($nextBadge !== null): ?>
          <p class="profile-summary__next">
            <?= sanitise($nextBadge['remaining']) ?> to earn <strong><?= sanitise($nextBadge['name']) ?></strong>
          </p>
        <?php endif; ?>
      </div>
      <a href="#account" class="btn btn-outline btn-sm">Edit account</a>
    </div>
    <dl class="profile-stats">
      <div class="profile-stats__item">
        <dt>Points</dt>
        <dd><?= number_format((int)$user['points']) ?></dd>
      </div>
      <div class="profile-stats__item">
        <dt>Current streak</dt>
        <dd><?= (int)$user['streak'] ?> <small><?= (int)$user['streak'] === 1 ? 'day' : 'days' ?></small></dd>
      </div>
      <div class="profile-stats__item">
        <dt>Challenges done</dt>
        <dd><?= (int)$challengeStats['completed'] ?></dd>
      </div>
      <div class="profile-stats__item">
        <dt>Badges earned</dt>
        <dd><?= $earnedBadges ?> <small>of <?= count($badges) ?></small></dd>
      </div>
    </dl>
  </section>

  <div class="profile-columns">
    <section class="card" aria-labelledby="impactTitle">
      <h2 class="card-title profile-card-title" id="impactTitle">CO₂ saved</h2>
      <p class="profile-impact__total"><?= sanitise((string)$impact['co2_kg']) ?> <small>kg in total</small></p>
      <?php if (empty($co2Data['labels'])): ?>
      <p class="card-copy">Your running total is drawn here after your first approved activity.</p>
      <?php else: ?>
      <div class="profile-impact__chart">
        <canvas id="co2Chart" role="img" aria-label="Line chart of your running total of CO₂ saved, now <?= sanitise((string)$impact['co2_kg']) ?> kg"></canvas>
      </div>
      <p class="profile-impact__equivalent">
        About the same as <strong><?= sanitise((string)$impact['plastic_bottles']) ?></strong> plastic bottles avoided,
        or <strong><?= sanitise((string)$impact['trees_equivalent']) ?></strong> of what one tree absorbs in a year.
      </p>
      <?php endif; ?>
    </section>

    <section class="card profile-history" aria-labelledby="historyTitle">
      <div class="profile-history__header">
        <h2 class="card-title profile-card-title" id="historyTitle">Activity history</h2>
        <?php if ($history): ?><small><?= count($history) ?> most recent</small><?php endif; ?>
      </div>
      <?php if (empty($history)): ?>
        <p class="card-copy">Nothing logged yet. Your activities appear here with the moderator's decision.</p>
        <a href="<?= BASE_URL ?>/participant/log_activity.php" class="btn btn-primary btn-sm mt-3">Log an activity</a>
      <?php else: ?>
        <div class="profile-history__scroller" tabindex="0" role="region" aria-labelledby="historyTitle">
          <ul>
            <?php foreach ($history as $row): ?>
              <?php $status = (string)$row['status']; ?>
              <li class="profile-history__item">
                <?php if (!empty($row['cat_icon'])): ?>
                  <img src="<?= BASE_URL ?>/assets/img/<?= sanitise($row['cat_icon']) ?>" alt="" width="24" height="24">
                <?php endif; ?>
                <div class="profile-history__body">
                  <p class="profile-history__description"><?= sanitise($row['description']) ?></p>
                  <p class="profile-history__meta">
                    <?= sanitise($row['cat_name']) ?>, <?= sanitise(date('j M', strtotime((string)$row['created_at']))) ?>
                    <?php if ($status !== 'approved'): ?>
                      <span class="activity-list__status status-<?= sanitise($status) ?>"><?= sanitise($status) ?></span>
                    <?php endif; ?>
                  </p>
                  <?php if ($status === 'rejected' && !empty($row['review_note'])): ?>
                    <p class="profile-history__note">Moderator: <?= sanitise($row['review_note']) ?></p>
                  <?php endif; ?>
                </div>
                <?php // Only an approved log has paid out, so nothing else shows points as earned. ?>
                <?php if ($status === 'approved'): ?>
                  <span class="profile-history__points">+<?= (int)$row['points'] ?> pts</span>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <section class="card" aria-labelledby="badgesTitle">
    <h2 class="card-title profile-card-title" id="badgesTitle">Badges</h2>
    <ul class="profile-badges">
      <?php foreach ($badges as $badge): ?>
        <?php
          $isEarned = !empty($badge['earned']);
          $progress = $isEarned ? null : badgeProgress((string)$badge['criteria'], $badgeStats);
          $percent  = $progress ? min(100, (int)floor($progress['value'] / max(1, $progress['target']) * 100)) : 0;
        ?>
        <li class="profile-badge<?= $isEarned ? '' : ' profile-badge--locked' ?>">
          <?php if (!empty($badge['icon'])): ?>
            <img src="<?= BASE_URL ?>/assets/img/<?= sanitise($badge['icon']) ?>" alt="" width="56" height="56">
          <?php endif; ?>
          <div class="profile-badge__body">
            <h3 class="profile-badge__name"><?= sanitise($badge['name']) ?></h3>
            <?php if ($isEarned): ?>
              <p class="profile-badge__hint">Earned <?= sanitise(date('j M Y', strtotime((string)$badge['earned_at']))) ?></p>
            <?php else: ?>
              <p class="profile-badge__hint"><?= sanitise(describeBadgeCriteria($badge['criteria'])) ?></p>
              <?php if ($progress): ?>
                <div class="profile-badge__progress">
                  <progress max="100" value="<?= $percent ?>" aria-label="Progress to <?= sanitise($badge['name']) ?>"></progress>
                  <span><?= $progress['value'] ?> / <?= $progress['target'] ?></span>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>

  <section class="card profile-account" id="account" aria-labelledby="accountTitle">
    <h2 class="card-title profile-card-title" id="accountTitle">Account</h2>

    <form method="POST" action="<?= $profileUrl ?>" enctype="multipart/form-data" class="profile-setting">
      <input type="hidden" name="csrf" value="<?= sanitise(csrfToken()) ?>">
      <input type="hidden" name="action" value="update_avatar">
      <div class="profile-setting__intro">
        <h3>Profile picture</h3>
        <p id="avatarHint">JPG, PNG, GIF or WebP, up to 5 MB.</p>
      </div>
      <div class="profile-setting__fields">
        <div class="form-group">
          <label for="avatar">Choose a picture</label>
          <input type="file" id="avatar" name="avatar" class="profile-file" required
                 aria-describedby="avatarHint" accept="image/jpeg,image/png,image/gif,image/webp">
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Upload picture</button>
      </div>
    </form>

    <form method="POST" action="<?= $profileUrl ?>" class="profile-setting">
      <input type="hidden" name="csrf" value="<?= sanitise(csrfToken()) ?>">
      <input type="hidden" name="action" value="update_profile">
      <div class="profile-setting__intro">
        <h3>Contact details</h3>
        <p>Your username is <strong><?= sanitise($username) ?></strong>. Ask an administrator if it needs to change.</p>
      </div>
      <div class="profile-setting__fields">
        <div class="form-group">
          <label for="profile_email">Email address</label>
          <input type="email" id="profile_email" name="email" autocomplete="email"
                 value="<?= sanitise($user['email'] ?? '') ?>" required>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Save email</button>
      </div>
    </form>

    <form method="POST" action="<?= $profileUrl ?>" class="profile-setting">
      <input type="hidden" name="csrf" value="<?= sanitise(csrfToken()) ?>">
      <input type="hidden" name="action" value="change_password">
      <div class="profile-setting__intro">
        <h3>Password</h3>
        <p id="passwordHint">At least 8 characters, with one uppercase letter and one number. Changing it signs out your other devices.</p>
      </div>
      <div class="profile-setting__fields">
        <div class="form-group">
          <label for="current_password">Current password</label>
          <input type="password" id="current_password" name="current_password"
                 autocomplete="current-password" required>
        </div>
        <div class="profile-setting__pair">
          <div class="form-group">
            <label for="new_password">New password</label>
            <input type="password" id="new_password" name="new_password"
                   autocomplete="new-password" aria-describedby="passwordHint" required>
          </div>
          <div class="form-group">
            <label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password"
                   autocomplete="new-password" required>
          </div>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">Change password</button>
      </div>
    </form>
  </section>
</div>

<script type="application/json" id="co2Data"><?= jsonForHtml($co2Data) ?></script>

<?php require_once __DIR__ . '/../layout/footer.php'; ?>
