<?php

declare(strict_types=1);

// phpcs:disable Squiz.Functions.GlobalFunction.Found
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
// phpcs:disable Magento2.Security.IncludeFile.FoundIncludeFile
// phpcs:disable Magento2.Security.Superglobal.SuperglobalUsageWarning
// phpcs:disable Generic.Files.LineLength.TooLong
// phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
// phpcs:disable Magento2.Security.LanguageConstruct.ExitUsage
// phpcs:disable Magento2.Security.LanguageConstruct.DirectOutput

use Magento\Framework\App\Bootstrap;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;

/**
 * @param string $startDir
 *
 * @return string
 */
function findMagentoRoot($startDir)
{
    $dir = $startDir;
    while (true) {
        if (is_file($dir.'/app/bootstrap.php') && is_file($dir.'/vendor/autoload.php')) {
            return $dir;
        }

        $parent = dirname($dir);
        if ($parent === $dir) {
            throw new RuntimeException('Cannot find Magento root from '.$startDir);
        }

        $dir = $parent;
    }
}

/**
 * @param SqlCacheIdProvider $provider
 * @param Registry $registry
 * @param string $sessionId
 * @param string $selectStr
 * @param array $bind
 *
 * @return array
 */
function providePhp(
    $provider,
    $registry,
    $sessionId,
    $selectStr,
    $bind
) {
    $registry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);
    $registry->unset(RegistryMetadataInterface::STATS);

    return $provider->provide(
        $selectStr,
        $bind,
        SqlCacheIdProvider::MODE_ONLY_PHP
    );
}

/**
 * @param SqlCacheIdProvider $provider
 * @param Registry $registry
 * @param string $sessionId
 * @param string $selectStr
 * @param array $bind
 *
 * @return array
 */
function provideFfi(
    $provider,
    $registry,
    $sessionId,
    $selectStr,
    $bind
) {
    $registry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);
    $registry->unset(RegistryMetadataInterface::STATS);

    return $provider->provide(
        $selectStr,
        $bind,
        SqlCacheIdProvider::MODE_ONLY_FFI
    );
}

$magentoRoot = findMagentoRoot(__DIR__);
require_once __DIR__.'/preload.php';
require $magentoRoot.'/app/bootstrap.php';

$bootstrap = Bootstrap::create(BP, $_SERVER);
$objectManager = $bootstrap->getObjectManager();

/** @var Registry $registry */
$registry = $objectManager->get(Registry::class);
/** @var SqlCacheIdProvider $provider */
$provider = $objectManager->get(SqlCacheIdProvider::class);

$cases = [
    [
        'session-1',
        "SELECT IFNULL(foo, 0) FROM t WHERE a != 'B' AND BINARY `sku` IN ('b','a','a')",
        [':id' => '001', ':path' => 'a/b', ':unicode' => "\xc4\x85\xc4\x87"],
    ],
    [
        'session-2',
        "SELECT * FROM t WHERE id IN (3,2,2,1,,) AND x IN (1,1) AND y IN (0,0)",
        [':max' => '9223372036854775808', ':min' => '-9223372036854775809', ':zero' => '-000'],
    ],
    [
        'session-3',
        "SELECT\n*\tFROM t WHERE path = 'a\\\\b' AND note = 'a/b'",
        [':slash' => "\\/", ':ctrl' => "\n", ':quote' => '"'],
    ],
    [
        'session-4',
        'SELECT weee_min_price FROM t',
        [':bad' => "\xc3\x28"],
    ],
    [
        'session-5',
        'SELECT * FROM t WHERE name = :name',
        [':bad' => "\xc3\x28"],
    ],
    [
        'session-6',
        "SELECT abinary\fsku, BINARY sku2, BINARY `sku3` FROM t WHERE raw = \0 AND id IN (10,2,10)",
        [],
    ],
    [
        'session-7',
        'SELECT * FROM t WHERE emoji = :emoji AND nested IN (in(b,a))',
        [':emoji' => "\xf0\x9f\x98\x80"],
    ],
    [
        'session-8',
        'SELECT COUNT(*) AS `count` FROM `inventory_source_stock_link` AS `issl` INNER JOIN `inventory_source` AS `is` ON issl.source_code = is.source_code INNER JOIN `inventory_source_item` AS `isi` ON issl.source_code = isi.source_code WHERE (issl.stock_id = 1) AND (is.enabled = 1) AND (isi.sku = \'24610\') AND (isi.status = 1)',
        [],
    ],
    [
        'session-9',
        <<<SQL
            SELECT `t_d`.`attribute_id`, `e`.`entity_id`, `t_d`.`value` AS `default_value`, `t_s`.`value` AS `store_value`, IF(t_s.value_id IS NULL, t_d.value, t_s.value) AS `value`
            FROM `catalog_product_entity_varchar` AS `t_d`
            INNER JOIN `catalog_product_entity` AS `e` ON e.entity_id = t_d.entity_id
            LEFT JOIN `catalog_product_entity_varchar` AS `t_s` ON t_s.attribute_id = t_d.attribute_id AND t_s.entity_id = t_d.entity_id AND t_s.store_id = 1
            WHERE (e.entity_id IN (6, 1246, 1257, 1283)) AND (t_d.attribute_id IN ('73', '87', '88', '89', '109', '110', '111', '121', '124', '135', '166', '177', '178', '1001', '1763', '1764', '1782', '1783', '1784', '1785')) AND (t_d.store_id = COALESCE(t_s.store_id, 0)) UNION ALL SELECT `t_d`.`attribute_id`, `e`.`entity_id`, `t_d`.`value` AS `default_value`, `t_s`.`value` AS `store_value`, IF(t_s.value_id IS NULL, t_d.value, t_s.value) AS `value` FROM `catalog_product_entity_text` AS `t_d` INNER JOIN `catalog_product_entity` AS `e` ON e.entity_id = t_d.entity_id LEFT JOIN `catalog_product_entity_text` AS `t_s` ON t_s.attribute_id = t_d.attribute_id AND t_s.entity_id = t_d.entity_id AND t_s.store_id = 1 WHERE (e.entity_id IN (6, 1246, 1257, 1283)) AND (t_d.attribute_id IN ('76', '1006', '1007', '1008', '1009', '1010', '1011', '1014', '1015', '1016', '1017', '1018', '1019', '1022', '1023', '1024', '1025', '1026', '1027', '1030', '1031', '1032', '1033', '1037', '1038', '1039', '1040', '1041', '1042', '1043', '1045', '1046', '1047', '1048', '1049', '1050', '1051', '1052', '1053', '1056', '1057', '1061', '1062', '1063', '1064', '1065', '1066', '1067', '1068', '1069', '1070', '1071', '1072', '1073', '1074', '1075', '1076', '1077', '1083', '1084', '1085', '1086', '1087', '1090', '1091', '1092', '1094', '1095', '1096', '1097', '1098', '1099', '1100', '1101', '1102', '1105', '1107', '1108', '1109', '1110', '1112', '1113', '1114', '1117', '1120', '1121', '1122', '1123', '1124', '1126', '1127', '1128', '1129', '1132', '1133', '1134', '1135', '1136', '1139', '1141', '1142', '1143', '1146', '1147', '1148', '1151', '1152', '1153', '1154', '1160', '1161', '1162', '1163', '1164', '1165', '1166', '1170', '1171', '1172', '1173', '1174', '1175', '1176', '1179', '1182', '1183', '1185', '1187', '1190', '1191', '1193', '1194', '1197', '1199', '1200', '1201', '1202', '1203', '1204', '1206', '1207', '1208', '1209', '1212', '1213', '1216', '1217', '1218', '1219', '1220', '1223', '1224', '1225', '1226', '1227', '1228', '1229', '1230', '1231', '1233', '1234', '1235', '1236', '1239', '1240', '1241', '1242', '1243', '1244', '1246', '1247', '1248', '1249', '1251', '1252', '1253', '1258', '1259', '1260', '1263', '1264', '1266', '1267', '1272', '1273', '1276', '1277', '1278', '1279', '1280', '1281', '1282', '1283', '1284', '1287', '1288', '1289', '1290', '1291', '1292', '1293', '1294', '1296', '1297', '1298', '1299', '1300', '1301', '1310', '1311', '1312', '1315', '1316', '1317', '1318', '1319', '1320', '1321', '1323', '1324', '1325', '1326', '1327', '1329', '1333', '1334', '1337', '1339', '1344', '1345', '1346', '1347', '1348', '1349', '1350', '1352', '1353', '1359', '1360', '1361', '1362', '1363', '1364', '1365', '1366', '1369', '1370', '1371', '1372', '1376', '1377', '1378', '1379', '1380', '1381', '1382', '1383', '1384', '1385', '1386', '1387', '1388', '1390', '1392', '1393', '1394', '1395', '1396', '1397', '1401', '1402', '1403', '1404', '1405', '1406', '1407', '1408', '1409', '1414', '1415', '1416', '1417', '1420', '1421', '1422', '1423', '1424', '1425', '1426', '1427', '1432', '1433', '1434', '1435', '1436', '1437', '1438', '1439', '1440', '1441', '1447', '1448', '1449', '1450', '1451', '1452', '1453', '1454', '1455', '1456', '1462', '1463', '1464', '1465', '1466', '1467', '1468', '1471', '1473', '1475', '1476', '1482', '1483', '1484', '1485', '1486', '1490', '1491', '1492', '1493', '1494', '1495', '1496', '1497', '1502', '1503', '1504', '1505', '1506', '1507', '1508', '1509', '1510', '1511', '1516', '1517', '1518', '1519', '1520', '1521', '1522', '1523', '1524', '1525', '1530', '1531', '1532', '1533', '1534', '1535', '1536', '1537', '1538', '1539', '1540', '1541', '1546', '1547', '1548', '1549', '1550', '1551', '1552', '1553', '1554', '1555', '1556', '1557', '1562', '1563', '1564', '1565', '1571', '1572', '1573', '1574', '1575', '1579', '1585', '1586', '1587', '1588', '1589', '1593', '1594', '1595', '1596', '1597', '1598', '1599', '1604', '1605', '1606', '1607', '1608', '1609', '1610', '1611', '1612', '1617', '1618', '1619', '1620', '1621', '1622', '1623', '1624', '1625', '1626', '1631', '1632', '1633', '1634', '1635', '1636', '1637', '1638', '1639', '1644', '1645', '1646', '1647', '1648', '1649', '1650', '1651', '1652', '1653', '1654', '1655', '1661', '1662', '1663', '1664', '1665', '1666', '1667', '1668', '1669', '1670', '1673', '1674', '1675', '1677', '1678', '1679', '1680', '1681', '1682', '1683', '1689', '1690', '1691', '1692', '1693', '1694', '1695', '1696', '1701', '1702', '1705', '1706', '1707', '1708', '1709', '1710', '1723', '1724', '1725', '1726', '1727', '1728', '1729', '1730', '1731', '1732', '1733', '1734', '1736', '1737', '1738', '1740', '1741', '1753', '1754', '1757')) AND (t_d.store_id = COALESCE(t_s.store_id, 0)) UNION ALL SELECT `t_d`.`attribute_id`, `e`.`entity_id`, `t_d`.`value` AS `default_value`, `t_s`.`value` AS `store_value`, IF(t_s.value_id IS NULL, t_d.value, t_s.value) AS `value` FROM `catalog_product_entity_decimal` AS `t_d` INNER JOIN `catalog_product_entity` AS `e` ON e.entity_id = t_d.entity_id LEFT JOIN `catalog_product_entity_decimal` AS `t_s` ON t_s.attribute_id = t_d.attribute_id AND t_s.entity_id = t_d.entity_id AND t_s.store_id = 1 WHERE (e.entity_id IN (6, 1246, 1257, 1283)) AND (t_d.attribute_id IN ('77', '78', '123', '173', '1035', '1036', '1044', '1058', '1059', '1060', '1080', '1081', '1082', '1088', '1089', '1093', '1118', '1119', '1125', '1138', '1149', '1150', '1155', '1156', '1157', '1158', '1159', '1167', '1168', '1169', '1177', '1180', '1184', '1188', '1189', '1221', '1222', '1232', '1237', '1238', '1245', '1250', '1255', '1256', '1257', '1261', '1262', '1265', '1268', '1269', '1270', '1271', '1274', '1275', '1285', '1286', '1295', '1302', '1303', '1304', '1305', '1306', '1307', '1308', '1309', '1313', '1314', '1322', '1328', '1330', '1331', '1332', '1335', '1336', '1338', '1340', '1341', '1342', '1343', '1351', '1354', '1355', '1356', '1357', '1358', '1367', '1368', '1373', '1374', '1375', '1391', '1398', '1399', '1400', '1410', '1411', '1412', '1413', '1418', '1419', '1428', '1429', '1430', '1431', '1442', '1443', '1444', '1445', '1446', '1457', '1458', '1459', '1460', '1461', '1469', '1470', '1472', '1474', '1477', '1478', '1479', '1480', '1481', '1487', '1488', '1489', '1498', '1499', '1500', '1501', '1512', '1513', '1514', '1515', '1526', '1527', '1528', '1529', '1542', '1543', '1544', '1545', '1558', '1559', '1560', '1561', '1566', '1567', '1568', '1569', '1570', '1576', '1577', '1578', '1580', '1581', '1582', '1583', '1584', '1590', '1591', '1592', '1600', '1601', '1602', '1603', '1613', '1614', '1615', '1616', '1627', '1628', '1629', '1630', '1640', '1641', '1642', '1643', '1656', '1657', '1658', '1659', '1660', '1671', '1672', '1676', '1684', '1685', '1686', '1687', '1688', '1697', '1698', '1699', '1700', '1703', '1704', '1739', '1742', '1743', '1744', '1745', '1746', '1747', '1748', '1749', '1750', '1751', '1752', '1755', '1756', '1758', '1759', '1760')) AND (t_d.store_id = COALESCE(t_s.store_id, 0)) UNION ALL SELECT `t_d`.`attribute_id`, `e`.`entity_id`, `t_d`.`value` AS `default_value`, `t_s`.`value` AS `store_value`, IF(t_s.value_id IS NULL, t_d.value, t_s.value) AS `value` FROM `catalog_product_entity_datetime` AS `t_d` INNER JOIN `catalog_product_entity` AS `e` ON e.entity_id = t_d.entity_id LEFT JOIN `catalog_product_entity_datetime` AS `t_s` ON t_s.attribute_id = t_d.attribute_id AND t_s.entity_id = t_d.entity_id AND t_s.store_id = 1 WHERE (e.entity_id IN (6, 1246, 1257, 1283)) AND (t_d.attribute_id IN ('79', '80', '94', '95')) AND (t_d.store_id = COALESCE(t_s.store_id, 0)) UNION ALL SELECT `t_d`.`attribute_id`, `e`.`entity_id`, `t_d`.`value` AS `default_value`, `t_s`.`value` AS `store_value`, IF(t_s.value_id IS NULL, t_d.value, t_s.value) AS `value` FROM `catalog_product_entity_int` AS `t_d` INNER JOIN `catalog_product_entity` AS `e` ON e.entity_id = t_d.entity_id LEFT JOIN `catalog_product_entity_int` AS `t_s` ON t_s.attribute_id = t_d.attribute_id AND t_s.entity_id = t_d.entity_id AND t_s.store_id = 1 WHERE (e.entity_id IN (6, 1246, 1257, 1283)) AND (t_d.attribute_id IN ('83', '97', '125', '128', '129', '131', '132', '133', '136', '1794')) AND (t_d.store_id = COALESCE(t_s.store_id, 0))
SQL
        ,
        [],
    ],
    [
        'session-10',
        <<<SQL
            SELECT `main_table`.*, GROUP_CONCAT(DISTINCT(stores.store_id)) AS `store_id`, GROUP_CONCAT(DISTINCT(layout_handles.layout_id)) AS `layout_handles`, `layout_handles`.`input_type`, `layout_handles`.`is_required`, COALESCE(SUBSTRING_INDEX(GROUP_CONCAT(decisions.is_accepted ORDER BY decisions.created_at DESC),",",1),0) AS `is_accepted` FROM `gdpr_agreement` AS `main_table`
            LEFT JOIN `gdpr_agreement_store` AS `stores` ON main_table.id=stores.agreement_id
            LEFT JOIN `gdpr_agreement_layout_handle` AS `layout_handles` ON main_table.id=layout_handles.agreement_id
            LEFT JOIN `gdpr_agreement_decision` AS `decisions` ON main_table.id=decisions.agreement_id AND decisions.customer_email="pczerkas_+lp3@gmail.com" AND decisions.store_id="1" WHERE (main_table.is_deleted=0) AND (stores.store_id=1) AND (is_active=1) AND (layout_id=8) GROUP BY `main_table`.`id`,
                `main_table`.`id` HAVING (is_accepted=0) OR (is_persistent=1) ORDER BY `sort_order` ASC
SQL
        ,
        [],
    ],
];

foreach ($cases as $idx => [$sessionId, $select, $bind]) {
    $php = providePhp(
        $provider,
        $registry,
        $sessionId,
        $select,
        $bind
    );
    $ffi = provideFfi(
        $provider,
        $registry,
        $sessionId,
        $select,
        $bind
    );
    if ($php !== $ffi) {
        fwrite(STDERR, 'Mismatch in case '.($idx + 1).PHP_EOL);
        fwrite(STDERR, 'PHP: '.var_export($php, true).PHP_EOL);
        fwrite(STDERR, 'C: '.var_export($ffi, true).PHP_EOL);
        exit(1);
    }
}

echo 'OK: PHP and FFI results match'.PHP_EOL;

$numOfLoops = 1000;
$mt = microtime(true);
for ($i = 0; $i < $numOfLoops; ++$i) {
    foreach ($cases as $idx => [$sessionId, $select, $bind]) {
        providePhp(
            $provider,
            $registry,
            $sessionId,
            $select,
            $bind
        );
    }
}
$php = microtime(true) - $mt;
echo 'PHP time: '.$php.PHP_EOL;

$mt = microtime(true);
for ($i = 0; $i < $numOfLoops; ++$i) {
    foreach ($cases as $idx => [$sessionId, $select, $bind]) {
        provideFfi(
            $provider,
            $registry,
            $sessionId,
            $select,
            $bind
        );
    }
}
$ffi = microtime(true) - $mt;
echo 'FFI time: '.$ffi.PHP_EOL;
