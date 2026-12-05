<?php
/**
 * The page of the component in the administrator area (docs/PHASE17.md 3.4). This file is read by old PHP versions too, so it only checks and hands over;
 * the page itself is includes/page.php.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

$app = Factory::getApplication();
if (!$app->getIdentity()->authorise('core.manage', 'com_threadsafeconnector')) {
    throw new RuntimeException('You may not manage this component.', 403);
}

require_once __DIR__ . '/includes/connector.php';

if (($problem = ThreadSafeConnectorJoomla::problem()) !== null) {
    echo '<h2>ThreadSafe Connector</h2><div class="alert alert-danger">' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . '</div>';

    return;
}
try {
    $agent = ThreadSafeConnectorJoomla::agent();
    require_once __DIR__ . '/includes/page.php';
    echo \ThreadSafeConnectorJoomlaPage\render($agent);
} catch (Throwable $e) {
    echo '<h2>ThreadSafe Connector</h2><div class="alert alert-danger">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
}
