<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    render_error_page(405, t('errors.method_not_allowed'), t('errors.logout_post'));
}

require_csrf_form();
destroy_session();
redirect('login.php');
