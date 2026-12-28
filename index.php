<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user() !== null) {
	redirect('dashboard/index.php');
}

redirect('login.php');