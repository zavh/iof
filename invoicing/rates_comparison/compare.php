<?php
require 'config_loader.php';
require 'btrc_rate_tree.php';
$config = load_config(__DIR__ . '/app.conf');
$pdo = get_webcdr_db_pdo($config);
$btrc_rates = buildRatesTree( $pdo, 'iog');
$query = rateBuilder('9375', $btrc_rates);
if($query['match'] == 'true'){
	$rate = $query['result'];
	var_dump($rate);
}
else var_dump($query);
?>
