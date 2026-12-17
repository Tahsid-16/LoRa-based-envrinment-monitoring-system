<?php
declare(strict_types=1);
require __DIR__ . '/lib/auth.php';

// Logging out is a POST with a CSRF token, so another website cannot log you out.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
    logout();
    start_session();
    flash('success', 'You have been logged out.');
    redirect('login.php');
}
redirect('index.php');
