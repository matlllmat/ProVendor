<?php
// includes/masthead.php
// Shared page masthead for Dashboard, Forecast, Events, and Settings.
// Expects explicit page variables set before inclusion:
//   $mhPage      (string)  Page label ("Dashboard", "Forecast", "Events", "Settings")
//   $mhPageHint  (string)  Descriptive subtitle shown as the label's native title tooltip
//   $mhStoreName (?string) Store name from users.store_name
//   $mhOwnerName (?string) Owner name from users.name
//   $mhRightSlot (?string) Optional pre-escaped HTML for right-aligned controls

$_mhEsc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$_mhPage     = trim((string) ($mhPage      ?? ''));
$_mhPageHint = trim((string) ($mhPageHint  ?? ''));
$_mhRawStore = trim((string) ($mhStoreName ?? ''));
$_mhRawOwner = trim((string) ($mhOwnerName ?? ''));
$_mhStore    = $_mhRawStore !== '' ? $_mhRawStore : 'Your store';
$_mhOwner    = $_mhRawOwner !== '' ? $_mhRawOwner : 'Not set';
$_mhRight    = trim((string) ($mhRightSlot ?? ''));
$_mhEditHref = BASE_URL . '/pages/import.view.php#profile';
?>
<header class="pv-masthead" aria-label="Store details">
    <div class="pv-masthead-main">
        <p class="pv-masthead-label">
            <span<?php if ($_mhPageHint !== ''): ?> title="<?php echo $_mhEsc($_mhPageHint); ?>"<?php endif; ?>><?php echo $_mhEsc($_mhPage); ?></span>
        </p>
        <h1 class="pv-masthead-title">
            <span class="pv-masthead-title-text" title="<?php echo $_mhEsc('Store name'); ?>"><?php echo $_mhEsc($_mhStore); ?></span>
        </h1>
        <p class="pv-masthead-sub">
            Owner: <span class="pv-masthead-owner-name" title="<?php echo $_mhEsc('Owner name'); ?>"><?php echo $_mhEsc($_mhOwner); ?></span><span class="pv-masthead-sep" aria-hidden="true"> · </span><a href="<?php echo $_mhEsc($_mhEditHref); ?>" class="pv-masthead-edit">Edit store details</a>
        </p>
    </div>
    <?php if ($_mhRight !== ''): ?>
    <div class="pv-masthead-right">
        <?php echo $_mhRight; ?>
    </div>
    <?php endif; ?>
</header>
