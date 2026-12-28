<?php
// The frame every public page shares. Everything that is not `body` is plain text and escaped here.
$h = static fn (mixed $text): string => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$file = static fn (string $path): string => $h($dir . '/' . $path . '?' . (@filemtime(ROOT_DIR . '/' . $path) ?: @filemtime(PLUGINS_DIR . '/' . preg_replace('~\Aplugins/~', '', $path)) ?: 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($title) ?></title>
<?php if ($about !== ''): ?><meta name="description" content="<?= $h($about) ?>"><?php endif ?>

<meta name="color-scheme" content="light dark">
<link rel="canonical" href="<?= $h($canonical) ?>">
<link rel="stylesheet" href="<?= $file('plugins/Porch/Assets/css/public.css') ?>">
<?php foreach ($css as $path): ?><link rel="stylesheet" href="<?= $file($path) ?>">
<?php endforeach ?>
<?php if ($accent !== ''): ?><link rel="stylesheet" href="<?= $h($base) ?>/accent">
<?php endif ?>
<?php if ($feed !== null): ?><link rel="alternate" type="application/atom+xml" href="<?= $h($base . $feed) ?>" title="<?= $h($name) ?>">
<?php endif ?>
</head>
<body>
<?= $body ?>

<footer class="pp-foot">
<?php if ($foot !== ''): ?><span><?= $h($foot) ?></span><?php endif ?>
<a href="<?= $h($base) ?>/privacy">Privacy</a>
</footer>
<?php foreach ($js as $path): ?><script src="<?= $file($path) ?>" defer></script>
<?php endforeach ?>
<?php if ($counts && $count !== null): ?><script src="<?= $file('plugins/Porch/Assets/js/hit.js') ?>" data-to="<?= $h($base) ?>/hit" data-path="<?= $h($count) ?>" defer></script>
<?php endif ?>
</body>
</html>
