<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Twig;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Torq\Shopware\Common\Model\Filter\NestedLinkCategories;
use Torq\Shopware\Common\Service\Filter\SearchCategoryFilterBuilder;
use Twig\TwigFunction;
use Twig\Extension\AbstractExtension;

class TwigExtensions extends AbstractExtension
{
    public function __construct(
        private EntityRepository $categoryRepository,
        private SearchCategoryFilterBuilder $searchCategoryFilterBuilder,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger)
    {
    }

    public function getFunctions()
    {
        return [
            new TwigFunction('json_decode', [$this, 'jsonDecode']),
            new TwigFunction('getCategoryTree', [$this, 'getCategoryTree']),
            new TwigFunction('getNestedLinkCategories', [$this, 'getNestedLinkCategories']),
            new TwigFunction('getNestedLinkCategoriesForSearch', [$this, 'getNestedLinkCategoriesForSearch']),
            new TwigFunction('randomUuid', [$this, 'randomUuid']),
            new TwigFunction('getRoutePageletPath', [$this, 'getRoutePageletPath'])
        ];
    }

    public function randomUuid(): string
    {
        return Uuid::randomHex();
    }

    /**
     * @param string $parameterText "name=value&name=value", where each value is literal text, not URL-encoded
     * @return string|null null when the route doesn't exist or doesn't accept the parameters
     */
    public function getRoutePageletPath(string $routeName, string $parameterText): ?string
    {
        try {
            return $this->urlGenerator->generate($routeName, $this->parseRouteParameters($parameterText));
        } catch (RoutingException $e) {
            $this->logger->warning('The route-pagelet CMS element cannot render the route "{route}".', [
                'route' => $routeName,
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * A name must start with a letter and contain only letters, digits and underscores. The routing component and
     * Shopware use names that start with an underscore or contain a hyphen. A parameter without a value is left out,
     * so that the route's own default applies.
     *
     * @return array<string, string>
     */
    private function parseRouteParameters(string $text): array
    {
        $parameters = [];

        foreach (explode('&', $text) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = trim($name);

            if ($value !== '' && preg_match('/^[a-z][a-z0-9_]*$/iD', $name) === 1) {
                $parameters[$name] = $value;
            }
        }

        return $parameters;
    }

    /**
     * Uses PHP json_decode to create a an array from a json string
     * 
     * @param string $str 
     * @return mixed 
     */
    public function jsonDecode(string $str){
        $arr = json_decode($str,true);
        return $arr;
    }

    /**
     * Nest categories by their path
     * 
     * @param CategoryCollection $categories
     * @param string $navigationCategoryId - Make sure we only nest categories that are under the navigation category
     * @return array
     */
    public function getCategoryTree(?string $categoryId, Context $context){

        if(!$categoryId){
            return new CategoryCollection();
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('parentId', $categoryId));
        $criteria->addAssociations(['children', 'children.children', 'children.children.children']);
        $categories = $this->categoryRepository->search($criteria, $context);

        return $categories;
    }

    public function getNestedLinkCategories(string $categoryId, Context $context): NestedLinkCategories{

        $criteria = new Criteria([$categoryId]);
        $criteria->setTitle('Nested Link Categories');
        $criteria->addAssociations(['children']);
        
        /** @var CategoryEntity $category */
        $category = $this->categoryRepository->search($criteria, $context)->first();


        $parents = [];

        $parentId = $category->getParentId();
        
        while($parentId){
            /** @var CategoryEntity $parent */
            $parent = $this->categoryRepository->search(new Criteria([$parentId]), $context)->first();
            $parents[] = $parent;
            $parentId = $parent->getParentId();
        }

        $parents = array_slice(array_reverse($parents),1);

        $parentCollection = new CategoryCollection();
        $parentCollection->fill($parents);

        $children = $category->getChildren();
        

        return new NestedLinkCategories($category, $parentCollection, $children);
    }

    public function getNestedLinkCategoriesForSearch(?string $filteredCat, ?array $categoryIds, SalesChannelContext $context): NestedLinkCategories{

        return $this->searchCategoryFilterBuilder->build($filteredCat, $categoryIds, $context);
    }
}