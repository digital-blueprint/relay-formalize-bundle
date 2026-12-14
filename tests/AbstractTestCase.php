<?php

declare(strict_types=1);

namespace Dbp\Relay\FormalizeBundle\Tests;

use Dbp\Relay\AuthorizationBundle\API\ResourceActionGrantService;
use Dbp\Relay\AuthorizationBundle\Entity\ResourceActionGrant;
use Dbp\Relay\AuthorizationBundle\Enums\ResourceType;
use Dbp\Relay\AuthorizationBundle\TestUtils\TestEntityManager as AuthorizationTestEntityManager;
use Dbp\Relay\AuthorizationBundle\TestUtils\TestResourceActionGrantServiceFactory;
use Dbp\Relay\BlobBundle\TestUtils\BlobTestUtils;
use Dbp\Relay\BlobBundle\TestUtils\TestEntityManager as BlobTestEntityManager;
use Dbp\Relay\BlobLibrary\Api\BlobApi;
use Dbp\Relay\BlobLibrary\Api\BlobApiError;
use Dbp\Relay\CoreBundle\Authorization\Serializer\EntityNormalizer;
use Dbp\Relay\CoreBundle\TestUtils\TestAuthorizationService;
use Dbp\Relay\FormalizeBundle\Authorization\AuthorizationService;
use Dbp\Relay\FormalizeBundle\EventSubscriber\ResolvingDynamicResourceGroupRequestedEventSubscriber;
use Dbp\Relay\FormalizeBundle\EventSubscriber\ResourceActionGrantAddedEventSubscriber;
use Dbp\Relay\FormalizeBundle\Service\FormalizeService;
use Dbp\Relay\FormalizeBundle\Service\SubmittedFileService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

abstract class AbstractTestCase extends WebTestCase
{
    public const AVAILABLE_RESOURCE_CLASS_ACTIONS = [
        AuthorizationService::FORM_RESOURCE_CLASS => [
            AuthorizationService::AVAILABLE_FORM_ITEM_ACTIONS,
            AuthorizationService::AVAILABLE_FORM_COLLECTION_ACTIONS,
        ],
        AuthorizationService::SUBMISSION_RESOURCE_CLASS => [
            AuthorizationService::AVAILABLE_SUBMISSION_ITEM_ACTIONS,
            AuthorizationService::AVAILABLE_SUBMISSION_COLLECTION_ACTIONS,
        ],
    ];

    public const TEST_FORM_SCHEMA = '{
            "type": "object",
            "properties": {
                "givenName": {
                  "type": "string"
                },
                "familyName": {
                  "type": "string"
                }
            },
            "required": ["givenName", "familyName"]
        }';
    public const TEST_FORM_SCHEMA_WITH_TEST_FILE = '{
            "type": "object",
            "properties": {
                "givenName": {
                  "type": "string"
                },
                "familyName": {
                  "type": "string"
                }
            },
            "required": ["givenName", "familyName"],
            "files": {
                "testFile": {
                    "minNumber": 1,
                    "maxNumber": 1,
                    "allowedMimeTypes": ["text/plain"]
                },
                "optionalFiles": {
                    "minNumber": 0,
                    "maxNumber": 2,
                    "allowedMimeTypes": ["text/plain", "application/pdf"]
                }
            }
        }';

    public const TEST_AVAILABLE_TAGS = [
        [
            'identifier' => 'tag1',
        ],
        [
            'identifier' => 'tag2',
        ],
        [
            'identifier' => 'tag3',
        ],
    ];

    public const TEXT_FILE_NAME = 'test.txt';
    public const TEXT_FILE_2_NAME = 'test-updated.txt';
    public const PDF_FILE_NAME = 'test.pdf';

    public const TEXT_FILE_PATH = __DIR__.'/Data/'.self::TEXT_FILE_NAME;
    public const TEXT_FILE_2_PATH = __DIR__.'/Data/'.self::TEXT_FILE_2_NAME;
    public const PDF_FILE_PATH = __DIR__.'/Data/'.self::PDF_FILE_NAME;

    protected const TEST_FORM_NAME = 'Test Form';

    protected const CURRENT_USER_IDENTIFIER = TestAuthorizationService::TEST_USER_IDENTIFIER;
    protected const ANOTHER_USER_IDENTIFIER = self::CURRENT_USER_IDENTIFIER.'_2';

    protected ?TestEntityManager $testEntityManager = null;
    protected ?AuthorizationService $authorizationService = null;
    protected ?FormalizeService $formalizeService = null;
    protected ?TestEventSubscriber $testSubmissionEventSubscriber = null;
    protected ?AuthorizationTestEntityManager $authorizationTestEntityManager = null;
    protected ?ResourceActionGrantService $resourceActionGrantService = null;
    protected ?SubmittedFileService $submittedFileService = null;
    protected ?BlobTestEntityManager $blobTestEntityManager = null;
    protected ?BlobApi $blobApi = null;

    /**
     * @return string[]
     */
    public static function getAllSubmissionActions(bool $includeOwn = true): array
    {
        $actions = AuthorizationService::SUBMISSION_ITEM_ACTIONS;
        if ($includeOwn) {
            $actions[] = AuthorizationService::OWN_ACTION;
        }

        return $actions;
    }

    public static function getAllFormActions(bool $includeOwn = true): array
    {
        $actions = AuthorizationService::FORM_ITEM_ACTIONS;
        if ($includeOwn) {
            $actions[] = AuthorizationService::OWN_ACTION;
        }

        return $actions;
    }

    /**
     * @throws BlobApiError
     */
    protected function setUp(): void
    {
        $kernel = self::bootKernel();

        $eventDispatcher = new EventDispatcher();
        $this->authorizationTestEntityManager = TestResourceActionGrantServiceFactory::createTestEntityManager(
            $kernel->getContainer());

        $this->resourceActionGrantService = TestResourceActionGrantServiceFactory::createTestResourceActionGrantService(
            $this->authorizationTestEntityManager->getEntityManager(),
            availableResourceClassActions: self::AVAILABLE_RESOURCE_CLASS_ACTIONS,
            currentUserIdentifier: self::CURRENT_USER_IDENTIFIER,
            eventDispatcher: $eventDispatcher);

        AuthorizationService::addOrUpdateRoles($this->resourceActionGrantService);

        $testConfig = TestUtils::getTestConfig();

        $this->authorizationService = new AuthorizationService(
            $this->resourceActionGrantService,
            new EntityNormalizer());
        TestAuthorizationService::setUp($this->authorizationService, self::CURRENT_USER_IDENTIFIER);
        $this->authorizationService->setConfig($testConfig);

        $this->testEntityManager = new TestEntityManager($kernel->getContainer());
        $this->blobTestEntityManager = new BlobTestEntityManager($kernel->getContainer());

        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $this->submittedFileService = new SubmittedFileService($this->testEntityManager->getEntityManager(), $kernel->getContainer());
        $this->submittedFileService->setConfig($testConfig);
        $this->blobApi = $this->submittedFileService->getBlobApi();

        $this->formalizeService = new FormalizeService(
            $this->testEntityManager->getEntityManager(),
            $eventDispatcher,
            $this->authorizationService,
            $this->submittedFileService
        );
        $this->formalizeService->setLogger(new ConsoleLogger(new BufferedOutput()));

        $this->testSubmissionEventSubscriber = new TestEventSubscriber();
        $eventDispatcher->addSubscriber(
            $this->testSubmissionEventSubscriber
        );
        $eventDispatcher->addSubscriber(
            new ResourceActionGrantAddedEventSubscriber(
                $this->formalizeService,
                $eventDispatcher
            )
        );
        $eventDispatcher->addSubscriber(
            new ResolvingDynamicResourceGroupRequestedEventSubscriber(
                $this->formalizeService
            )
        );

        $this->login(self::CURRENT_USER_IDENTIFIER);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        BlobTestUtils::tearDown();
    }

    protected function reset(): void
    {
        $this->authorizationService->reset();
        $this->submittedFileService->reset();
        $this->testEntityManager->getEntityManager()->clear();
        $this->resourceActionGrantService->reset();
    }

    protected function selectWhere(array $results, callable $where): array
    {
        return array_values(array_filter($results, $where));
    }

    protected function containsResource(array $resources, mixed $resource): bool
    {
        foreach ($resources as $res) {
            if ($resource->getIdentifier() === $res->getIdentifier()) {
                return true;
            }
        }

        return false;
    }

    protected function assertResourcesAreAPermutationOf(array $resourcesA, array $resourcesB): void
    {
        $this->assertTrue(count($resourcesA) === count($resourcesB)
            && count($resourcesA) === count(array_uintersect($resourcesA, $resourcesB,
                function ($resourceA, $resourceB) {
                    return strcmp($resourceA->getIdentifier(), $resourceB->getIdentifier());
                })), 'resource arrays are no permutation of each other');
    }

    protected function login(?string $userIdentifier): void
    {
        TestAuthorizationService::setUp($this->authorizationService, $userIdentifier);
        TestResourceActionGrantServiceFactory::login($this->resourceActionGrantService, $userIdentifier);
    }

    protected function assertIsPermutationOf(array $array1, array $array2): void
    {
        $this->assertTrue($this->isPermutationOf($array1, $array2), "arrays are no permutations of each other: \nExpected: "
            .json_encode($array1)." \nActual:   ".json_encode($array2));
    }

    protected function isPermutationOf(array $array1, array $array2): bool
    {
        return count($array1) === count($array2)
            && count($array1) === count(array_intersect($array1, $array2));
    }

    protected function addResourceActionGrant(
        string $resourceClass,
        ?string $resourceIdentifier,
        string $action,
        ?string $userIdentifier = null,
        ?string $dynamicGroupIdentifier = null,
        bool $isResourceGroup = false
    ): ResourceActionGrant {
        return $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            $resourceClass,
            $resourceIdentifier,
            resourceType: $isResourceGroup ?
                ResourceType::DYNAMIC_RESOURCE_GROUP :
                ResourceType::RESOURCE,
            action: $action,
            userIdentifier: $userIdentifier,
            dynamicUserGroupIdentifier: $dynamicGroupIdentifier
        );
    }
}
