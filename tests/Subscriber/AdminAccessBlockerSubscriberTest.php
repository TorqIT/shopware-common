<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Tests\Subscriber;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Torq\Shopware\Common\Subscriber\AdminAccessBlockerSubscriber;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class AdminAccessBlockerSubscriberTest extends TestCase
{
    private const ALLOWED_IP = '203.0.113.7';

    private const OUTSIDE_IP = '198.51.100.20';

    private const ALLOWED_LIST = "203.0.113.0/24\r\n\r\n 192.0.2.10 \n2001:db8::/32";

    private const BLOCKED_PAGE = 'admin blocked';

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    #[DataProvider('adminPaths')]
    public function testBlocksAdminPathsForOtherAddresses(string $method, string $path): void
    {
        $response = $this->handle($method, $path, self::OUTSIDE_IP);

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[DataProvider('adminPaths')]
    public function testAllowsAdminPathsForListedAddresses(string $method, string $path): void
    {
        foreach ([self::ALLOWED_IP, '192.0.2.10', '2001:db8::1', '::ffff:203.0.113.8'] as $ip) {
            static::assertSame(Response::HTTP_OK, $this->handle($method, $path, $ip)->getStatusCode(), $ip);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adminPaths(): iterable
    {
        yield 'administration' => ['GET', '/admin'];
        yield 'token' => ['POST', '/api/oauth/token'];
        yield 'single sign-on' => ['GET', '/api/oauth/sso/config'];
        yield 'entity API' => ['GET', '/api/product'];
        yield 'sync API' => ['POST', '/api/_action/sync'];
        yield 'Admin API proxy' => ['POST', '/api/_proxy/store-api/abc/checkout/cart'];
        yield 'password recovery' => ['POST', '/api/_action/user/user-recovery'];
        yield 'import-export download' => ['GET', '/api/_action/import-export/file/download'];
        yield 'encoded token path' => ['POST', '/api/%6Fauth/token'];
        yield 'encoded administration path' => ['GET', '/%61dmin'];
    }

    public function testRendersTheAdministration404Page(): void
    {
        static::assertSame(self::BLOCKED_PAGE, $this->handle('GET', '/admin', self::OUTSIDE_IP)->getContent());
    }

    #[DataProvider('openPaths')]
    public function testLeavesOtherRoutesOpen(string $method, string $path): void
    {
        static::assertSame(Response::HTTP_OK, $this->handle($method, $path, self::OUTSIDE_IP)->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function openPaths(): iterable
    {
        yield 'storefront' => ['GET', '/'];
        yield 'storefront page that starts with the admin path' => ['GET', '/administrator-tools'];
        yield 'Store API' => ['POST', '/store-api/context'];
        yield 'public Admin API route' => ['GET', '/api/_info/health-check'];
    }

    public function testComparesWholeAddresses(): void
    {
        $response = $this->handle('POST', '/api/oauth/token', '192.0.2.100');

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testBlocksEveryoneWhenNoEntryIsAnAddress(): void
    {
        $response = $this->handle('POST', '/api/oauth/token', self::ALLOWED_IP, allowedIps: '203.0.113.7:443');

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testBlocksRequestsWithoutAClientAddress(): void
    {
        static::assertSame(Response::HTTP_NOT_FOUND, $this->handle('POST', '/api/oauth/token', null)->getStatusCode());
    }

    #[DataProvider('inactiveSettings')]
    public function testBlocksNothingWhenInactive(bool $enabled, ?string $allowedIps): void
    {
        $response = $this->handle('POST', '/api/oauth/token', self::OUTSIDE_IP, $enabled, $allowedIps);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function inactiveSettings(): iterable
    {
        yield 'disabled' => [false, self::ALLOWED_LIST];
        yield 'no list' => [true, null];
        yield 'empty list' => [true, " \n "];
    }

    public function testUsesTheForwardedAddressFromTrustedProxiesOnly(): void
    {
        $forwarded = ['X-Forwarded-For' => self::ALLOWED_IP];

        static::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->handle('POST', '/api/oauth/token', '10.0.0.2', headers: $forwarded)->getStatusCode()
        );

        Request::setTrustedProxies(['10.0.0.2'], Request::HEADER_X_FORWARDED_FOR);

        static::assertSame(
            Response::HTTP_OK,
            $this->handle('POST', '/api/oauth/token', '10.0.0.2', headers: $forwarded)->getStatusCode()
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function handle(
        string $method,
        string $path,
        ?string $clientIp,
        bool $enabled = true,
        ?string $allowedIps = self::ALLOWED_LIST,
        array $headers = [],
    ): Response {
        $routes = new RouteCollection();
        $routes->add('administration.index', $this->route('/admin', false));
        $routes->add('api.oauth.token', $this->route('/api/oauth/token', false));
        $routes->add('api.oauth.sso.config', $this->route('/api/oauth/sso/config', false));
        $routes->add('api.product.list', $this->route('/api/product', true));
        $routes->add('api.action.sync', $this->route('/api/_action/sync', true));
        $routes->add('api.proxy', $this->route('/api/_proxy/store-api/{salesChannelId}/{path}', true, ['path' => '.*']));
        $routes->add('api.action.user.user-recovery', $this->route('/api/_action/user/user-recovery', false));
        $routes->add('api.action.import_export.file.download', $this->route('/api/_action/import-export/file/download', false));
        $routes->add('api.info.health.check', $this->route('/api/_info/health-check', false));
        $routes->add('store-api.context', $this->route('/store-api/context', true));
        $routes->add('frontend.home.page', $this->route('/', false));
        $routes->add('frontend.navigation.page', $this->route('/administrator-tools', false));

        $config = new StaticSystemConfigService([
            'TorqShopwareCommon.config.restrictAdminByIP' => $enabled,
            'TorqShopwareCommon.config.restrictAdminIPList' => $allowedIps,
        ]);
        $twig = new Environment(new ArrayLoader([
            '@TorqShopwareCommon/administration/error-404.html.twig' => self::BLOCKED_PAGE,
        ]));

        $requestStack = new RequestStack();
        $context = new RequestContext();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener(new UrlMatcher($routes, $context), $requestStack, $context));
        $dispatcher->addSubscriber(new AdminAccessBlockerSubscriber('admin', $config, $twig));
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            $exception = $event->getThrowable();
            if ($exception instanceof HttpExceptionInterface) {
                $event->setResponse(new Response('', $exception->getStatusCode()));
            }
        });
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

        $request = Request::create($path, $method);
        $request->server->remove('REMOTE_ADDR');
        if ($clientIp !== null) {
            $request->server->set('REMOTE_ADDR', $clientIp);
        }
        $request->headers->add($headers);

        return $kernel->handle($request);
    }

    /**
     * @param array<string, string> $requirements
     */
    private function route(string $path, bool $authRequired, array $requirements = []): Route
    {
        return new Route($path, [
            '_controller' => static fn (): Response => new Response('ok'),
            'auth_required' => $authRequired,
        ], $requirements);
    }
}
