<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Tests\Storefront;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Bridge\Twig\Extension\HttpKernelExtension;
use Symfony\Bridge\Twig\Extension\HttpKernelRuntime;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Fragment\FragmentHandler;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Torq\Shopware\Common\Fragment\ShopwareInlineFragmentRenderer;
use Torq\Shopware\Common\Service\Filter\SearchCategoryFilterBuilder;
use Torq\Shopware\Common\Twig\TwigExtensions;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

class RoutePageletElementTest extends TestCase
{
    private const TEMPLATE_DIR = __DIR__ . '/../../src/Resources/views/storefront/element';

    private const LIST_ROUTE = 'frontend.test.list';

    private const DETAIL_ROUTE = 'frontend.test.detail';

    private ?Request $subRequest = null;

    /**
     * @var list<array<string, mixed>>
     */
    private array $warnings = [];

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('parameterTexts')]
    public function testPassesParametersToTheRoute(string $text, array $query, string $view = 'all'): void
    {
        $html = $this->renderElement(self::LIST_ROUTE, $text);

        static::assertSame('<p>rendered</p>', $html);
        static::assertSame($query, $this->subRequest?->query->all());
        static::assertSame(['view' => $view], $this->subRequest->attributes->get('_route_params'));
        static::assertSame([], $this->warnings);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2?: string}>
     */
    public static function parameterTexts(): iterable
    {
        yield 'no text' => ['', []];
        yield 'placeholder' => ['view=open', [], 'open'];
        yield 'placeholder and query' => ['view=open&startDate=-7 Days&page_2=x', ['startDate' => '-7 Days', 'page_2' => 'x'], 'open'];
        yield 'spaces around names' => ['a=1& b=2& view =open', ['a' => '1', 'b' => '2'], 'open'];
        yield 'value with equals signs' => ['key=abc==', ['key' => 'abc==']];
        yield 'value with a slash' => ['folder=a/b/', ['folder' => 'a/b/']];
        yield 'value is literal text' => ['name=a%20b+c', ['name' => 'a%20b+c']];
        yield 'no value uses the default' => ['view=&a=&b', []];
        yield 'zero is a value' => ['a=0', ['a' => '0']];
        yield 'empty pairs' => ['&a=1&&=2&', ['a' => '1']];
        yield 'names that are not plain' => ['_a=1& _b=1&c-d=1&e.f=1&g[]=1&h[_i]=1&%5Fj=1&2=1&ü=1&k=1', ['k' => '1']];
    }

    public function testOnlyTheRouteSetsRequestAttributes(): void
    {
        $this->renderElement(self::LIST_ROUTE, '');
        $attributes = $this->subRequest?->attributes->all();

        $this->renderElement(self::LIST_ROUTE, 'a=1&b=2');

        static::assertSame($attributes, $this->subRequest?->attributes->all());
    }

    public function testKeepsTheContextToken(): void
    {
        $this->renderElement(self::LIST_ROUTE, '');

        static::assertSame('token', $this->subRequest?->headers->get('sw-context-token'));
    }

    #[DataProvider('unusableConfigs')]
    public function testRendersNothingAndLogsTheRoute(?string $routeName, ?string $text): void
    {
        static::assertSame('', $this->renderElement($routeName, $text));
        static::assertNull($this->subRequest);
        static::assertSame([$routeName ?? ''], array_column($this->warnings, 'route'));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function unusableConfigs(): iterable
    {
        yield 'required placeholder is missing' => [self::DETAIL_ROUTE, null];
        yield 'required placeholder has no value' => [self::DETAIL_ROUTE, 'id='];
        yield 'value breaks the requirement' => [self::DETAIL_ROUTE, 'id=abc'];
        yield 'placeholder value has a slash' => [self::LIST_ROUTE, 'view=a/b'];
        yield 'unknown route' => ['frontend.test.unknown', 'a=1'];
        yield 'no route name' => [null, null];
    }

    /**
     * Shopware turns the generator's requirement check off outside the dev environment.
     */
    #[DataProvider('valuesThatBreakARequirement')]
    public function testRendersNothingWithoutTheRequirementCheck(string $routeName, string $text): void
    {
        static::assertSame('', $this->renderElement($routeName, $text, false));
        static::assertNull($this->subRequest);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valuesThatBreakARequirement(): iterable
    {
        yield 'value breaks the requirement' => [self::DETAIL_ROUTE, 'id=abc'];
        yield 'placeholder value has a slash' => [self::LIST_ROUTE, 'view=a/b'];
    }

    private function renderElement(?string $routeName, ?string $parameterText, bool $debug = true): string
    {
        $this->subRequest = null;
        $this->warnings = [];

        $controller = ['_controller' => [$this, 'pageletController']];
        $routes = new RouteCollection();
        $routes->add(self::LIST_ROUTE, new Route('/list/{view}', $controller + ['view' => 'all']));
        $routes->add(self::DETAIL_ROUTE, new Route('/detail/{id}', $controller, ['id' => '\d+']));

        $requestStack = new RequestStack();
        $context = new RequestContext();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener(new UrlMatcher($routes, $context), $requestStack, $context));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

        $urlGenerator = new UrlGenerator($routes, $context);
        $urlGenerator->setStrictRequirements($debug ? true : null);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message, array $context): void {
            $this->warnings[] = $context;
        });

        $twig = new Environment(new FilesystemLoader(self::TEMPLATE_DIR));
        $twig->addExtension(new HttpKernelExtension());
        $twig->addExtension(new TwigExtensions(
            $this->createMock(EntityRepository::class),
            $this->createMock(SearchCategoryFilterBuilder::class),
            $urlGenerator,
            $logger
        ));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            HttpKernelRuntime::class => static fn () => new HttpKernelRuntime(
                new FragmentHandler($requestStack, [new ShopwareInlineFragmentRenderer($kernel, $dispatcher)], $debug)
            ),
        ]));

        $mainRequest = Request::create('/');
        $mainRequest->headers->set('sw-context-token', 'token');
        $requestStack->push($mainRequest);

        return trim($twig->render('cms-element-route-pagelet.html.twig', [
            'element' => ['config' => [
                'routeName' => ['value' => $routeName],
                'routeParam' => ['value' => $parameterText],
            ]],
        ]));
    }

    public function pageletController(Request $request): Response
    {
        $this->subRequest = $request;

        return new Response('<p>rendered</p>');
    }
}
