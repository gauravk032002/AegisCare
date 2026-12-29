<?php
require_once 'includes/auth.php';
aegis_destroy_session();
header("Location: index.php?logged_out=true");
exit();
?>