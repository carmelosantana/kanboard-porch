<header class="pp-head"><a class="pp-name" href="<?= $this->text->e($base) ?>/"><?= $this->text->e($page['title']) ?></a></header>
<main class="pp-text">
<h1>Privacy</h1>
<p>This page sets no cookies and keeps nothing in your browser.</p>
<?php if ($counts): ?>
<p>It counts visits on the server that shows it. A visit is the page, the time, the site you came from, your country, your language, the width of your screen, and the kind of browser and device. Your address is never stored. It is mixed with a secret that changes every day, so nobody can tell that two days were the same person.</p>
<p>If your browser asks not to be tracked, your visit is not counted.</p>
<?php else: ?>
<p>It does not count visits.</p>
<?php endif ?>
<p>What you type into a form on this page goes to the people who run it, and nowhere else. It is never shown here.</p>
</main>
