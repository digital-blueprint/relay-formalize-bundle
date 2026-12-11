<?php

declare(strict_types=1);

namespace Dbp\Relay\FormalizeBundle\Tests\Rest;

use Dbp\Relay\CoreBundle\TestUtils\TestUserSession;
use Dbp\Relay\FormalizeBundle\Entity\Submission;
use Dbp\Relay\FormalizeBundle\Rest\FormProvider;
use Dbp\Relay\FormalizeBundle\Rest\PatchSubmissionController;
use Dbp\Relay\FormalizeBundle\Rest\PostSubmissionController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Serializer\SerializerInterface;

abstract class AbstractSubmissionControllerTestCase extends RestTestCase
{
    protected ?PatchSubmissionController $patchSubmissionController = null;
    protected ?PostSubmissionController $postSubmissionController = null;

    protected function setUp(): void
    {
        parent::setUp();

        $userSession = new TestUserSession(self::CURRENT_USER_IDENTIFIER, isAuthenticated: true);

        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('serializer');
        $this->postSubmissionController = new PostSubmissionController(
            $this->formalizeService, $this->submittedFileService, $this->authorizationService, $serializer,
            new FormProvider($this->formalizeService, $this->authorizationService, self::createRequestStack()));
        $this->postSubmissionController->__injectUserSession($userSession);

        $this->patchSubmissionController = $this->createPatchSubmissionController(new LockFactory(new InMemoryStore()));
    }

    protected function createPatchSubmissionController(LockFactory $lockFactory): PatchSubmissionController
    {
        $controller = new PatchSubmissionController(
            $this->formalizeService, $this->submittedFileService, $this->authorizationService, $lockFactory);
        $controller->__injectUserSession(new TestUserSession(self::CURRENT_USER_IDENTIFIER, isAuthenticated: true));

        return $controller;
    }

    protected function postSubmission(?string $formIdentifier, ?string $dataFeedElement = null, ?int $submissionState = null,
        ?array $tags = null, array $files = [], bool $testDeprecateJsonLd = false): Submission
    {
        if ($testDeprecateJsonLd) {
            $submissionData = [];
            if ($formIdentifier !== null) {
                $submissionData['form'] = '/formalize/forms/'.$formIdentifier;
            }
            if ($dataFeedElement !== null) {
                $submissionData['dataFeedElement'] = $dataFeedElement;
            }
            if ($submissionState !== null) {
                $submissionData['submissionState'] = $submissionState;
            }
            $request = Request::create('http://formalize.net/formalize/submissions', 'POST',
                server: ['CONTENT_TYPE' => 'application/ld+json'],
                content: json_encode($submissionData));
        } else {
            $parameters = [];
            if ($formIdentifier !== null) {
                $parameters['form'] = '/formalize/forms/'.$formIdentifier;
            }
            if ($dataFeedElement !== null) {
                $parameters['dataFeedElement'] = $dataFeedElement;
            }
            if ($submissionState !== null) {
                $parameters['submissionState'] = $submissionState;
            }
            if ($tags !== null) {
                $parameters['tags'] = json_encode($tags, flags: JSON_THROW_ON_ERROR);
            }
            $request = Request::create('http://formalize.net/formalize/submissions', 'POST', $parameters,
                files: $files, server: ['CONTENT_TYPE' => 'multipart/form-data']);
        }

        return $this->postSubmissionController->__invoke($request);
    }

    protected function patchSubmission(string $submissionIdentifier, ?string $dataFeedElement = null, ?int $submissionState = null,
        ?array $tags = null, array $files = [], array $filesToDelete = []): Submission
    {
        $parameters = [];
        if ($dataFeedElement !== null) {
            $parameters['dataFeedElement'] = $dataFeedElement;
        }
        if ($submissionState !== null) {
            $parameters['submissionState'] = $submissionState;
        }
        if ($tags !== null) {
            $parameters['tags'] = json_encode($tags, flags: JSON_THROW_ON_ERROR);
        }
        if (false === empty($filesToDelete)) {
            $toDelete = [];
            foreach ($filesToDelete as $fileIdentifier) {
                $toDelete[$fileIdentifier] = 'null';
            }
            $parameters['submittedFiles'] = $toDelete;
        }
        $request = Request::create('http://formalize.net/formalize/submissions/'.$submissionIdentifier, 'PATCH', $parameters,
            files: $files, server: ['CONTENT_TYPE' => 'multipart/form-data']);

        return $this->patchSubmissionController->__invoke($submissionIdentifier, $request);
    }
}
