<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\Guard;
use Modules\Warehouse\PriceController;
use Modules\Warehouse\SaleController;
use Modules\Warehouse\StockController;
use Modules\Warehouse\WarehouseStatsController;

/**
 * ТЗ 2.2: склад, цены и продажи (23.10). Менеджер получает только stock.view / prices.propose / sales.*.
 * Адреса: /api/v1/stock…, /api/v1/prices…, /api/v1/sales… (объявлены в module.json: api_prefixes).
 * Состояние двери (качество и местонахождение), отчёты и доступ менеджера к фото остаются в ядре.
 */
return static function (Router $router): void {
    $stock = new StockController();
    $prices = new PriceController();
    $sales = new SaleController();
    $stats = new WarehouseStatsController();
    $router->get('/api/v1/stock',                     Guard::auth([$stock, 'index'],  'stock.view'));
    $router->get('/api/v1/stock/doors/{id}',          Guard::auth([$stock, 'show'],   'stock.view'));
    $router->get('/api/v1/stock/stats',               Guard::auth([$stats, 'summary'], 'sales.view_all'));
    $router->get('/api/v1/prices',                    Guard::auth([$prices, 'index'], 'stock.view'));
    $router->get('/api/v1/prices/pending-count',      Guard::auth([$prices, 'pendingCount'], 'prices.approve'));
    $router->post('/api/v1/prices',                   Guard::auth([$prices, 'store'], 'prices.propose'));
    $router->post('/api/v1/prices/{id}/approve',      Guard::auth([$prices, 'approve'], 'prices.approve'));
    $router->post('/api/v1/prices/{id}/reject',       Guard::auth([$prices, 'reject'],  'prices.approve'));
    $router->get('/api/v1/sales',                     Guard::auth([$sales, 'index'],  ['sales.view_all', 'sales.create']));
    $router->get('/api/v1/sales/managers',            Guard::auth([$stats, 'managers'], 'sales.view_all'));
    $router->post('/api/v1/sales',                    Guard::auth([$sales, 'store'],  'sales.create'));
    $router->post('/api/v1/sales/{id}/void',          Guard::auth([$sales, 'void'],   'sales.void'));
};
