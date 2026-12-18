<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_post()) {
    csrf_verify();
    do_logout();
    redirect('login.php');
}
redirect('dashboard.php');
