<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Tests\Checkout;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Commercial\B2B\EmployeeManagement\Domain\Login\AbstractEmployeeCartTokenResolver;
use Shopware\Commercial\B2B\EmployeeManagement\Entity\Employee\EmployeeEntity;
use Shopware\Commercial\B2B\EmployeeManagement\Entity\Employee\EmployeeStatus;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Exception\CustomerNotFoundByIdException;
use Shopware\Core\Checkout\Customer\ImitateCustomerTokenGenerator;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractLogoutRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\CartRestorer;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Torq\Shopware\Common\Checkout\Customer\SalesChannel\ImitateEmployeeRoute;

class ImitateEmployeeRouteTest extends TestCase
{
    private const CUSTOMER_ID = '0190e6b0a6f07bd3b5c8a0e8f3b6a001';

    private const EMPLOYEE_ID = '0190e6b0a6f07bd3b5c8a0e8f3b6a002';

    private const USER_ID = '0190e6b0a6f07bd3b5c8a0e8f3b6a003';

    private ?Criteria $employeeCriteria = null;

    protected function setUp(): void
    {
        if (!class_exists(EmployeeEntity::class)) {
            static::markTestSkipped('Needs Shopware Commercial (B2B employee management).');
        }
    }

    public function testLooksUpTheEmployeeOnlyUnderTheTokenCustomerIfActive(): void
    {
        $this->route([$this->employee()])->imitateEmployeeLogin($this->data(), $this->context());

        $filters = $this->employeeEqualsFilters();
        static::assertSame(self::CUSTOMER_ID, $filters['businessPartnerCustomerId'] ?? null);
        static::assertTrue($filters['businessPartnerCustomer.active'] ?? null);
    }

    public function testLooksUpOnlyAnActiveEmployeeOfANonGuestCompany(): void
    {
        $this->route([$this->employee()])->imitateEmployeeLogin($this->data(), $this->context());

        $filters = $this->employeeEqualsFilters();
        static::assertSame(EmployeeStatus::ACTIVE->value, $filters['status'] ?? null);
        static::assertFalse($filters['businessPartnerCustomer.guest'] ?? null);
    }

    public function testRejectsAnEmployeeOutsideTheTokenCustomerWithoutLoggingOut(): void
    {
        $context = $this->context(loggedIn: true);
        $logoutRoute = $this->createMock(AbstractLogoutRoute::class);
        $logoutRoute->expects(static::never())->method('logout');

        $this->expectException(CustomerNotFoundByIdException::class);

        $this->route([], $logoutRoute)->imitateEmployeeLogin($this->data(), $context);
    }

    public function testAttributesTheSessionToTheAdminUser(): void
    {
        $context = $this->context();
        $context->expects(static::once())->method('setImitatingUserId')->with(self::USER_ID);

        $this->route([$this->employee()])->imitateEmployeeLogin($this->data(), $context);
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeEqualsFilters(): array
    {
        $filters = [];
        foreach ($this->employeeCriteria?->getFilters() ?? [] as $filter) {
            if ($filter instanceof EqualsFilter) {
                $filters[$filter->getField()] = $filter->getValue();
            }
        }

        return $filters;
    }

    /**
     * @param list<EmployeeEntity> $employees
     */
    private function route(array $employees, ?AbstractLogoutRoute $logoutRoute = null): ImitateEmployeeRoute
    {
        $employeeRepository = $this->createMock(EntityRepository::class);
        $employeeRepository->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context) use ($employees): EntitySearchResult {
                $this->employeeCriteria = $criteria;

                return new EntitySearchResult('b2b_employee', \count($employees), new EntityCollection($employees), null, $criteria, $context);
            }
        );

        $cartTokenResolver = $this->createMock(AbstractEmployeeCartTokenResolver::class);
        $cartTokenResolver->method('loadEmployeeToken')->willReturn('employee-cart-token');

        $cartRestorer = $this->createMock(CartRestorer::class);
        $cartRestorer->method('restoreByToken')->willReturnArgument(2);

        return new ImitateEmployeeRoute(
            $this->createMock(AccountService::class),
            $this->createMock(ImitateCustomerTokenGenerator::class),
            $logoutRoute ?? $this->createMock(AbstractLogoutRoute::class),
            $this->createMock(AbstractSalesChannelContextFactory::class),
            new EventDispatcher(),
            $this->createMock(DataValidator::class),
            $employeeRepository,
            $cartTokenResolver,
            $this->createMock(SalesChannelContextPersister::class),
            $cartRestorer,
        );
    }

    private function data(): RequestDataBag
    {
        return new RequestDataBag([
            'token' => 'imitation-token',
            'customerId' => self::CUSTOMER_ID,
            'employeeId' => self::EMPLOYEE_ID,
            'userId' => self::USER_ID,
        ]);
    }

    private function context(bool $loggedIn = false): SalesChannelContext&MockObject
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getSalesChannelId')->willReturn('0190e6b0a6f07bd3b5c8a0e8f3b6a004');
        $context->method('getToken')->willReturn('context-token');
        $context->method('getCustomer')->willReturn($loggedIn ? $this->customer() : null);

        return $context;
    }

    private function employee(): EmployeeEntity
    {
        $employee = new EmployeeEntity();
        $employee->internalSetEntityData('b2b_employee', new FieldVisibility([]));
        $employee->setId(self::EMPLOYEE_ID);
        $employee->setBusinessPartnerCustomer($this->customer());

        return $employee;
    }

    private function customer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(self::CUSTOMER_ID);

        return $customer;
    }
}
