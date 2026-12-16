<?php
/**
 * The page of the component in the administrator area (docs/PHASE17.md 3.4). This file is read by old PHP versions too, so it only checks and hands over;
 * the page itself is includes/page.php.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

$app = Factory::getApplication();
// The page is for a Super User (core.admin of the site itself, so no asset is named).
if (!$app->getIdentity()->authorise('core.admin')) {
    throw new RuntimeException('Only a Super User may open the ThreadSafe Connector.', 403);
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
