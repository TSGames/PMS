<?php

namespace Pms\Backend\Http;

use Pms\Backend\Controller\Controller;
use Pms\Backend\Http\Middleware\CsrfMiddleware;
use Pms\Backend\View\Layout;
use Pms\Support\Auth;
use Pms\Support\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/**
 * Baut die Anwendung auf und beantwortet die Anfrage.
 *
 * Slim übernimmt Routing und Antwort; die Bereiche selbst bleiben einfache
 * Controller, die HTML zurückgeben.
 */
final class Kernel
{
    /** @var array<string, class-string<Controller>> */
    private const CONTROLLERS = [
        'home' => \Pms\Backend\Controller\HomeController::class,
        'config' => \Pms\Backend\Controller\ConfigController::class,
        'menu' => \Pms\Backend\Controller\MenuController::class,
        'user' => \Pms\Backend\Controller\UserController::class,
        'cat' => \Pms\Backend\Controller\CatController::class,
        'subcat' => \Pms\Backend\Controller\SubcatController::class,
        'item' => \Pms\Backend\Controller\ItemController::class,
        'item_restore' => \Pms\Backend\Controller\ItemRestoreController::class,
        'item_recover' => \Pms\Backend\Controller\ItemRecoverController::class,
        'var' => \Pms\Backend\Controller\VarController::class,
        'poll' => \Pms\Backend\Controller\PollController::class,
        'bans' => \Pms\Backend\Controller\BansController::class,
        'events' => \Pms\Backend\Controller\EventsController::class,
        'backup' => \Pms\Backend\Controller\BackupController::class,
        'activity' => \Pms\Backend\Controller\ActivityController::class,
        'share_landing' => \Pms\Backend\Controller\ShareLandingController::class,
        'weekly_report' => \Pms\Backend\Controller\WeeklyReportController::class,
        'modules' => \Pms\Backend\Controller\ModulesController::class,
    ];

    /**
     * @param list<array{action: string, label: string}> $modules Verfügbare Module
     * @param string $moduleContent Ausgabe des aufgerufenen Moduls
     */
    public static function run(array $modules = [], string $moduleContent = ''): void
    {
        $app = AppFactory::create();
        $app->setBasePath(Routes::basePath());

        self::registerRoutes($app, $modules, $moduleContent);

        $app->add(new CsrfMiddleware($app->getResponseFactory()));
        $app->addRoutingMiddleware();

        // Slim führt Middleware in umgekehrter Reihenfolge aus: Was zuletzt
        // hinzukommt, läuft zuerst. Diese muss deshalb NACH dem Routing
        // eingehängt werden, damit sie DAVOR an die Reihe kommt - sonst
        // meldet das Routing für /admin/ längst einen 404.
        $app->add(new Middleware\TrailingSlashMiddleware($app->getResponseFactory()));
        $app->addErrorMiddleware((bool)ini_get('display_errors'), true, true);

        $app->run();
    }

    /**
     * Schnittstellen, die JSON liefern: Aktion => Klasse mit handle().
     *
     * @var array<string, class-string>
     */
    private const ENDPOINTS = [
        'xlsx_import_ajax' => XlsxEndpoint::class,
        'crop_image_ajax' => CropEndpoint::class,
        'options_ajax' => OptionsEndpoint::class,
        'image_ajax' => ImageEndpoint::class,
        'share_target' => ShareTargetEndpoint::class,
        'push_ajax' => PushEndpoint::class,
    ];

    /** Beantwortet diese Aktion eine Schnittstelle statt einer Seite? */
    public static function isEndpoint(string $action): bool
    {
        return isset(self::ENDPOINTS[$action]);
    }

    /** @param list<array{action: string, label: string}> $modules */
    private static function registerRoutes(App $app, array $modules, string $moduleContent): void
    {
        $methods = ['GET', 'POST'];

        // Schnittstellen ohne Seitenausgabe
        foreach (self::ENDPOINTS as $action => $endpoint) {
            $app->map($methods, Routes::all()[$action], static function (ServerRequestInterface $request, ResponseInterface $response) use ($action, $endpoint) {
                Request::bind($request, $action);
                $endpoint::handle();
                return $response;
            });
        }

        // Abmelden und offene Vorgänge wurden bereits beim Start verarbeitet
        foreach (['logout', 'load_last', 'update'] as $action) {
            $app->map($methods, Routes::all()[$action], static fn(ServerRequestInterface $request, ResponseInterface $response)
                => self::page($request, $response, 'home', $modules, $moduleContent));
        }

        // Endpoints of modules: JSON or files, no page frame
        $app->map($methods, Routes::MODULE_ENDPOINT_PATH, static function (ServerRequestInterface $request, ResponseInterface $response, array $args): never {
            Request::bind($request, '');
            self::moduleEndpoint((string)($args['modul'] ?? ''), (string)($args['endpoint'] ?? ''), $request->getMethod());
        });

        // Module
        $app->map($methods, Routes::MODULE_PATH, static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($modules, $moduleContent) {
            // An enabled module with an area of its own runs through its
            // controller like any other area
            $action = Routes::MODULE_ACTION_PREFIX . (string)($args['modul'] ?? '');
            if (Routes::moduleOf($action) !== '') {
                return self::page($request, $response, $action, $modules, $moduleContent);
            }

            Request::bind($request, '');
            $response->getBody()->write(self::render($moduleContent, '', $modules));
            return $response;
        });

        // Die Bereiche des Backends
        foreach (self::CONTROLLERS as $action => $class) {
            $app->map($methods, Routes::all()[$action], static fn(ServerRequestInterface $request, ResponseInterface $response)
                => self::page($request, $response, $action, $modules, $moduleContent));
        }

        // Frühere Adressform: GET wird umgeleitet, POST direkt beantwortet,
        // damit abgeschickte Formulare alter Seiten nicht verloren gehen.
        $app->map($methods, Routes::LEGACY_PATH, static function (ServerRequestInterface $request, ResponseInterface $response) use ($modules, $moduleContent) {
            $action = Routes::currentAction();

            if ($request->getMethod() === 'GET') {
                $query = $request->getQueryParams();
                unset($query['action']);
                $target = Routes::path($action) . ($query === [] ? '' : '?' . http_build_query($query));
                return $response->withStatus(301)->withHeader('Location', $target);
            }

            // Eine Schnittstelle muss auch über die alte Adresse JSON liefern
            // und nicht die Startseite - sonst bekommt das Skript HTML zurück
            if (self::isEndpoint($action)) {
                Request::bind($request, $action);
                self::ENDPOINTS[$action]::handle();
                return $response;
            }

            return self::page($request, $response, $action, $modules, $moduleContent);
        });
    }

    /**
     * Runs an admin endpoint of a module. Only for logged-in users who may
     * open the module's area, and on POST only with a valid CSRF token.
     * Every refusal is JSON, since a script asked.
     */
    private static function moduleEndpoint(string $module, string $endpoint, string $method): never
    {
        // Ends the script itself, like the other endpoints: Slim would
        // otherwise send its own status line (200) over the endpoint's
        if (!Auth::hasBackendAccess()) {
            self::refuse('Authentifizierung erforderlich', 401);
        }
        if ($method === 'POST' && !\Pms\Support\Csrf::check()) {
            self::refuse('Ungültiges Sicherheitstoken', 403);
        }

        $manifest = \Pms\Module\Registry::find($module);
        $controller = $manifest?->controller ?? '';
        if ($controller !== '' && is_subclass_of($controller, Controller::class)) {
            /** @var Controller $instance */
            $instance = new $controller();
            if ($instance->permissionError() !== null) {
                self::refuse('Keine Berechtigung', 403);
            }
        }

        if (!\Pms\Module\Registry::runEndpoint($module, $endpoint, true)) {
            self::refuse('Unbekannte Schnittstelle', 404);
        }
        exit;
    }

    private static function refuse(string $message, int $status): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Führt einen Bereich aus und gibt die fertige Seite zurück.
     *
     * @param list<array{action: string, label: string}> $modules
     */
    private static function page(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $action,
        array $modules,
        string $moduleContent
    ): ResponseInterface {
        Request::bind($request, $action);

        if (!Auth::hasBackendAccess()) {
            // Ohne gültige Sitzung wird nichts verarbeitet
            if ($request->getMethod() === 'POST' && !Request::submitted('login')) {
                \Pms\Support\Flash::error(
                    'Aus Sicherheitsgründen wurde die Sitzung beendet.<br>'
                    . 'Bitte geben Sie Ihre Zugangsdaten erneut ein'
                );
            }
            // Die Anmeldemaske ist eine gewöhnliche Seite, kein Fehler
            $response->getBody()->write(self::renderLogin());
            return $response;
        }

        // A moderator with module rights only reaches those modules and the
        // page for pictures shared from the phone; anything else leads to
        // the first of the modules
        if (!Auth::isLoggedIn()) {
            $own = Routes::moduleOf($action);
            if (!($own !== '' && Auth::mayUseModule($own)) && $action !== 'share_landing') {
                $first = Auth::moduleIds()[0] ?? '';
                return $response->withStatus(303)->withHeader('Location', Routes::path(Routes::MODULE_ACTION_PREFIX . $first));
            }
        }

        $module = Routes::moduleOf($action) !== '' ? '' : Routes::currentModule();
        if ($module !== '') {
            $response->getBody()->write(self::render($moduleContent, '', $modules));
            return $response;
        }

        try {
            $content = self::content($action);
        } catch (RedirectSignal $signal) {
            return $response->withStatus($signal->status())->withHeader('Location', $signal->target());
        }

        $response->getBody()->write(self::render($content, $action, $modules));
        return $response;
    }

    /** HTML des Inhaltsbereichs einer Aktion. */
    private static function content(string $action): string
    {
        $blocking = UpdateGate::render();
        if ($blocking !== null) {
            return $blocking;
        }

        $module = \Pms\Module\Registry::find(Routes::moduleOf($action));
        $class = $module !== null ? $module->controller : (self::CONTROLLERS[$action] ?? self::CONTROLLERS['home']);
        if (!is_subclass_of($class, Controller::class)) {
            $class = self::CONTROLLERS['home'];
        }
        /** @var Controller $controller */
        $controller = new $class();

        return $controller->permissionError() ?? $controller->handle();
    }

    /** @param list<array{action: string, label: string}> $modules */
    private static function render(string $content, string $action, array $modules): string
    {
        ob_start();
        Layout::render($content, $action, $modules);
        return (string)ob_get_clean();
    }

    private static function renderLogin(): string
    {
        $rememberedName = '';
        if (!empty($_COOKIE['login_id'])) {
            $rememberedName = (string)from_db('user', (int)$_COOKIE['login_id'], 'name');
        }

        ob_start();
        Layout::renderLogin($rememberedName);
        return (string)ob_get_clean();
    }
}
