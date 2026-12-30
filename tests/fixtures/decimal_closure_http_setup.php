<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('H_SCRIPT_FINANCIAL_TEST')!=='1' || getenv('DB_NAME')!=='fixture') exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';
$db=new HScript\Database\Connection();if (!$db->open(getenv('DB_HOST'),'fixture',getenv('DB_USER'),getenv('DB_PASSWORD'))) exit(1);
$db->replace('Cfg',['Module'=>'Sys','Prop'=>'AdminMail','Val'=>'']);
$db->update('Plans',['pPerc'=>'1.00','pNPer'=>100],'','pID=1');
$db->replace('Cfg',['Module'=>'Telemetry','Prop'=>'PublicMetrics','Val'=>'{"platforms":5}']);
echo "Synthetic exact read/public HTTP fixtures ready.\n";
