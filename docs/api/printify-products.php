<?php
// GET -> the clothing products currently published in Amber's Printify store (cached 5 minutes). Read by the store page.
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json');
header('Cache-Control: public, max-age=60');
echo json_encode(['products' => printify_products()]);
