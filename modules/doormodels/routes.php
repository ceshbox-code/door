<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\Guard;
use Modules\Doormodels\Controller;

return static function (Router $router): void {
    $c = new Controller();
    $router->post('/api/v1/doormodels/scan', Guard::auth([$c, 'scan'], 'doormodels.scan'));
    $router->get('/api/v1/doormodels', Guard::auth([$c, 'index'], 'doormodels.view'));
    $router->get('/api/v1/doormodels/doors', Guard::auth([$c, 'doors'], 'doormodels.view'));
    $router->post('/api/v1/doormodels/fix', Guard::auth([$c, 'fix'], 'doormodels.manage'));
    $router->post('/api/v1/doormodels/save', Guard::auth([$c, 'save'], 'doormodels.manage'));
    $router->post('/api/v1/doormodels/models', Guard::auth([$c, 'create'], 'doormodels.manage'));
    $router->get('/api/v1/doormodels/models/{id}', Guard::auth([$c, 'show'], 'doormodels.view'));
    $router->post('/api/v1/doormodels/models/{id}/delete', Guard::auth([$c, 'delete'], 'doormodels.manage'));
    $router->post('/api/v1/doormodels', Guard::auth([$c, 'assign'], 'doormodels.manage'));
};
