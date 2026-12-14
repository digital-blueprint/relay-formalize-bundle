<?php

declare(strict_types=1);

namespace Dbp\Relay\FormalizeBundle\Tests\Rest;

use Dbp\Relay\CoreBundle\Exception\ApiError;
use Dbp\Relay\FormalizeBundle\Authorization\AuthorizationService;
use Dbp\Relay\FormalizeBundle\Entity\Submission;
use Dbp\Relay\FormalizeBundle\Entity\SubmittedFile;
use Dbp\Relay\FormalizeBundle\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Uid\Uuid;

class PatchSubmissionControllerTest extends AbstractSubmissionControllerTestCase
{
    #[TestWith(['a0000000-0000-4000-8000-000000000000'])]
    #[TestWith(['A0000000-0000-4000-8000-000000000000'])]
    public function testPatchLoadsSubmissionAfterWaitingForConcurrentUpdate(string $requestIdentifier): void
    {
        $form = $this->addForm(
            allowedSubmissionStates: Submission::SUBMISSION_STATE_DRAFT | Submission::SUBMISSION_STATE_SUBMITTED,
            actionsAllowedWhenSubmitted: [
                AuthorizationService::READ_SUBMISSION_ACTION,
                AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ]
        );
        $identifier = 'a0000000-0000-4000-8000-000000000000';
        $this->testEntityManager->addSubmission($form, submissionState: Submission::SUBMISSION_STATE_DRAFT,
            creatorId: self::CURRENT_USER_IDENTIFIER, identifier: $identifier);
        $this->reset(); // Simulate a new request with empty in-memory caches.

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->with(true)->willReturnCallback(function () use ($identifier): bool {
            // Simulate the first request committing while this request waits for the lock.
            $this->testEntityManager->getEntityManager()->getConnection()->update(
                'formalize_submissions', ['submission_state' => Submission::SUBMISSION_STATE_SUBMITTED],
                ['identifier' => $identifier]);

            return true;
        });
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects(self::once())->method('createLock')->with('formalize-submission-'.$identifier)->willReturn($lock);
        $this->patchSubmissionController = $this->createPatchSubmissionController($lockFactory);

        $updatedSubmission = $this->patchSubmission($requestIdentifier, submissionState: Submission::SUBMISSION_STATE_SUBMITTED);

        $this->assertTrue($updatedSubmission->isSubmitted());
        $this->assertFalse($this->testSubmissionEventSubscriber->wasSubmissionSubmittedPostEventCalled());
        $this->assertTrue($this->testSubmissionEventSubscriber->wasUpdateSubmissionPostEventCalled());
    }

    public function testPatchRejectsInvalidSubmissionIdentifierBeforeLocking(): void
    {
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects(self::never())->method('createLock');
        $this->patchSubmissionController = $this->createPatchSubmissionController($lockFactory);

        try {
            $this->patchSubmission('invalid-submission-identifier');
            $this->fail('Expected an ApiError for the invalid identifier.');
        } catch (ApiError $apiError) {
            $this->assertSame(Response::HTTP_NOT_FOUND, $apiError->getStatusCode());
            $this->assertSame('formalize:submission-not-found', $apiError->getErrorId());
        }
    }

    public function testPatchReleasesLockOnError(): void
    {
        $identifier = Uuid::v4()->toRfc4122();
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->with(true)->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);
        $this->patchSubmissionController = $this->createPatchSubmissionController($lockFactory);

        $this->expectException(ApiError::class);
        $this->patchSubmission($identifier);
    }

    public function testPatchSubmissionWithManageFormPermission()
    {
        // test with tags
        $form = $this->addForm();
        $dataFeedElement = json_encode(['firstName' => 'John']);
        $submission = $this->addSubmission($form, $dataFeedElement, creatorId: self::ANOTHER_USER_IDENTIFIER);

        $submissionPersistence = $this->getSubmission($submission->getIdentifier());
        $this->assertEquals($dataFeedElement, $submissionPersistence->getDataFeedElement());

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::MANAGE_ACTION, self::CURRENT_USER_IDENTIFIER);

        $dataFeedElement = json_encode(['firstName' => 'Joni']);
        $tags = [AbstractTestCase::TEST_AVAILABLE_TAGS[0]['identifier'], AbstractTestCase::TEST_AVAILABLE_TAGS[1]['identifier']];
        $submissionUpdated = $this->patchSubmission($submission->getIdentifier(), $dataFeedElement, tags: $tags);
        $this->assertEquals($dataFeedElement, $submissionUpdated->getDataFeedElement());
        $this->assertEquals($tags, $submissionUpdated->getTags());
        $this->assertIsPermutationOf([...AuthorizationService::SUBMISSION_ITEM_ACTIONS, ...AuthorizationService::TAG_ACTIONS],
            $submissionUpdated->getGrantedActions());

        $gotSubmission = $this->getSubmission($submission->getIdentifier());
        $this->assertEquals($submission->getDataFeedElement(), $gotSubmission->getDataFeedElement());
        $this->assertEquals($submission->getTags(), $gotSubmission->getTags());
        $this->assertIsPermutationOf($submission->getGrantedActions(), $gotSubmission->getGrantedActions());

        $this->testEntityManager->updateForm($form, actionsAllowedWhenSubmitted: [AuthorizationService::READ_SUBMISSION_ACTION]);

        $this->authorizationService->reset();
        $submissionUpdated = $this->patchSubmission($submission->getIdentifier(), $dataFeedElement);
        $this->assertIsPermutationOf([...AuthorizationService::SUBMISSION_ITEM_ACTIONS, ...AuthorizationService::TAG_ACTIONS],
            $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionWithUpdateFormSubmissionsPermission()
    {
        // test without tags
        $form = $this->addForm(availableTags: null);
        $dataFeedElement = json_encode(['firstName' => 'John']);
        $submission = $this->addSubmission($form, $dataFeedElement, creatorId: self::ANOTHER_USER_IDENTIFIER);

        $submissionPersistence = $this->getSubmission($submission->getIdentifier());
        $this->assertEquals($dataFeedElement, $submissionPersistence->getDataFeedElement());
        $this->assertEquals([], $submissionPersistence->getTags());

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::READ_SUBMISSIONS_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::UPDATE_SUBMISSIONS_ACTION, self::CURRENT_USER_IDENTIFIER);

        $dataFeedElement = json_encode(['firstName' => 'Joni']);
        $submissionUpdated = $this->patchSubmission($submission->getIdentifier(), $dataFeedElement);
        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertEquals($dataFeedElement, $submissionUpdated->getDataFeedElement());
        $this->assertEquals([], $submissionUpdated->getTags());
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ...AuthorizationService::TAG_ACTIONS,
        ], $submissionUpdated->getGrantedActions());

        $gotSubmission = $this->getSubmission($submission->getIdentifier());
        $this->assertEquals($submission->getIdentifier(), $gotSubmission->getIdentifier());
        $this->assertEquals($dataFeedElement, $gotSubmission->getDataFeedElement());
        $this->assertEquals([], $gotSubmission->getTags());
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ...AuthorizationService::TAG_ACTIONS,
        ], $gotSubmission->getGrantedActions());

        $this->testEntityManager->updateForm($form, actionsAllowedWhenSubmitted: [AuthorizationService::READ_SUBMISSION_ACTION]);

        $this->authorizationService->reset();
        $submissionUpdated = $this->patchSubmission($submission->getIdentifier(), $dataFeedElement);
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ...AuthorizationService::TAG_ACTIONS,
        ], $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionDraftWithUpdateFormSubmissionsPermission()
    {
        $form = $this->addForm(
            allowedSubmissionStates: Submission::SUBMISSION_STATE_DRAFT);

        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $submission = $this->addSubmission($form,
            submissionState: Submission::SUBMISSION_STATE_DRAFT, creatorId: self::ANOTHER_USER_IDENTIFIER);

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::UPDATE_SUBMISSIONS_ACTION, self::CURRENT_USER_IDENTIFIER);

        try {
            $this->login(self::CURRENT_USER_IDENTIFIER);
            $this->patchSubmission($submission->getIdentifier());
            $this->fail('exception was not thrown as expected');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    public function testPatchSubmissionGrantBasedAuthorization()
    {
        // user has a grant to read a submission of a form (with grant-based submission authorization)
        $form = $this->addForm(
            grantBasedSubmissionAuthorization: true,
            actionsAllowedWhenSubmitted: [
                AuthorizationService::READ_SUBMISSION_ACTION,
                AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ]
        );
        $submission = $this->addSubmission($form);

        $rag = $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_RESOURCE_CLASS, $submission->getIdentifier(),
            AuthorizationService::READ_SUBMISSION_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->authorizationTestEntityManager->addResourceActionGrant(
            $rag->getAuthorizationResource(),
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            self::CURRENT_USER_IDENTIFIER
        );

        $submissionUpdated = $this->patchSubmission($submission->getIdentifier());

        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            AuthorizationService::READ_TAGS_ACTION,
        ], $submissionUpdated->getGrantedActions());

        $this->authorizationTestEntityManager->addResourceActionGrant($rag->getAuthorizationResource(),
            AuthorizationService::MANAGE_ACTION, self::ANOTHER_USER_IDENTIFIER);

        $this->login(self::ANOTHER_USER_IDENTIFIER);
        $this->authorizationService->reset();
        $submissionUpdated = $this->patchSubmission($submission->getIdentifier());

        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertIsPermutationOf([AuthorizationService::MANAGE_ACTION, AuthorizationService::READ_TAGS_ACTION], $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionDraftGrantBasedAuthorization()
    {
        // user has a grant to update a submission of a form (with grant-based submission authorization),
        // however update is not allowed when the submission is in submitted state,
        // but for drafts it ok
        $form = $this->addForm(
            grantBasedSubmissionAuthorization: true,
            allowedSubmissionStates: Submission::SUBMISSION_STATE_DRAFT,
            actionsAllowedWhenSubmitted: []);

        $submission = $this->addSubmission($form, submissionState: Submission::SUBMISSION_STATE_DRAFT);

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_RESOURCE_CLASS, $submission->getIdentifier(),
            AuthorizationService::READ_SUBMISSION_ACTION, self::CURRENT_USER_IDENTIFIER);
        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_RESOURCE_CLASS, $submission->getIdentifier(),
            AuthorizationService::UPDATE_SUBMISSION_ACTION, self::CURRENT_USER_IDENTIFIER);

        $submissionUpdated = $this->patchSubmission($submission->getIdentifier());

        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            AuthorizationService::READ_TAGS_ACTION,
        ], $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionCreatorBasedAuthorization()
    {
        // user may update their own submission to a form (with creator-based submission authorization)
        $form = $this->addForm(
            grantBasedSubmissionAuthorization: false,
            actionsAllowedWhenSubmitted: [
                AuthorizationService::READ_SUBMISSION_ACTION,
                AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ]
        );
        $submission = $this->addSubmission($form, creatorId: self::CURRENT_USER_IDENTIFIER);

        $submissionUpdated = $this->patchSubmission($submission->getIdentifier());

        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertIsPermutationOf([
            AuthorizationService::READ_SUBMISSION_ACTION,
            AuthorizationService::UPDATE_SUBMISSION_ACTION,
            AuthorizationService::READ_TAGS_ACTION,
        ], $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionCreatorBasedAuthorizationUpdateNotAllowedWhenSubmitted()
    {
        // user may update their own submission to a form (with creator-based submission authorization),
        // however, update is not allowed when the submission is in submitted state
        $form = $this->addForm(
            grantBasedSubmissionAuthorization: false,
            actionsAllowedWhenSubmitted: []);
        $submission = $this->addSubmission($form, creatorId: self::CURRENT_USER_IDENTIFIER);

        try {
            $this->patchSubmission($submission->getIdentifier());
            $this->fail('exception was not thrown as expected');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    public function testPatchSubmissionDraftCreatorBasedAuthorization()
    {
        // user may update their own submission to a form (with creator-based submission authorization),
        // however, update is not allowed when the submission is in submitted state,
        // but for drafts it ok
        $form = $this->addForm(
            grantBasedSubmissionAuthorization: false,
            allowedSubmissionStates: Submission::SUBMISSION_STATE_DRAFT,
            actionsAllowedWhenSubmitted: []);

        $submission = $this->addSubmission($form, submissionState: Submission::SUBMISSION_STATE_DRAFT,
            creatorId: self::CURRENT_USER_IDENTIFIER);

        $submissionUpdated = $this->patchSubmission($submission->getIdentifier());

        $this->assertEquals($submission->getIdentifier(), $submissionUpdated->getIdentifier());
        $this->assertIsPermutationOf([...AuthorizationService::SUBMISSION_ITEM_ACTIONS, AuthorizationService::READ_TAGS_ACTION], $submissionUpdated->getGrantedActions());
    }

    public function testPatchSubmissionWithoutPermissions()
    {
        $form = $this->addForm();
        $submission = $this->addSubmission($form, '{"firstName" : "John"}',
            creatorId: self::ANOTHER_USER_IDENTIFIER);

        try {
            $this->patchSubmission($submission->getIdentifier());
            $this->fail('exception was not thrown as expected');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    public function testPatchSubmissionWrongPermissions()
    {
        $form = $this->addForm();
        $submission = $this->addSubmission($form, '{"firstName" : "John"}',
            creatorId: self::ANOTHER_USER_IDENTIFIER);

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::READ_SUBMISSIONS_ACTION, self::CURRENT_USER_IDENTIFIER);

        try {
            $this->patchSubmission($submission->getIdentifier());
            $this->fail('exception was not thrown as expected');
        } catch (ApiError $apiError) {
            $this->assertEquals(Response::HTTP_FORBIDDEN, $apiError->getStatusCode());
        }
    }

    public function testPatchSubmissionWithFiles()
    {
        // user may update their own submission to a form (with creator-based submission authorization)
        $form = $this->addForm(
            actionsAllowedWhenSubmitted: [
                AuthorizationService::READ_SUBMISSION_ACTION,
                AuthorizationService::UPDATE_SUBMISSION_ACTION,
            ]
        );

        $this->authorizationTestEntityManager->addAuthorizationResourceAndActionGrant(
            AuthorizationService::SUBMISSION_COLLECTION_RESOURCE_CLASS, $form->getIdentifier(),
            AuthorizationService::CREATE_SUBMISSIONS_ACTION, self::CURRENT_USER_IDENTIFIER);
        $submission = $this->postSubmission($form->getIdentifier(), '{"firstName" : "John"}',
            files: [
                'cv' => self::createUploadedTestFile(),
                'birthCertificate' => self::createUploadedTestFile(self::PDF_FILE_PATH),
            ]);

        $this->assertCount(2, $submission->getSubmittedFiles());
        /** @var SubmittedFile[] $submittedCV */
        $submittedCV = $this->selectWhere($submission->getSubmittedFiles()->toArray(),
            function (SubmittedFile $submittedFile) {
                return $submittedFile->getFileAttributeName() === 'cv'
                    && Uuid::isValid($submittedFile->getIdentifier())
                    && $submittedFile->getFileName() === self::TEXT_FILE_NAME
                    && $submittedFile->getFileSize() === filesize(self::TEXT_FILE_PATH)
                    && $submittedFile->getMimeType() === 'text/plain';
            });
        $this->assertCount(1, $submittedCV);

        $updatedSubmission = $this->patchSubmission($submission->getIdentifier(),
            '{"firstName" : "Joni"}',
            files: [
                'cv' => self::createUploadedTestFile(self::TEXT_FILE_2_PATH),
            ], filesToDelete: [$submittedCV[0]->getIdentifier()]);

        $this->assertCount(2, $updatedSubmission->getSubmittedFiles());
        $this->assertCount(1, $this->selectWhere($submission->getSubmittedFiles()->toArray(),
            function (SubmittedFile $submittedFile) {
                return $submittedFile->getFileAttributeName() === 'cv'
                    && Uuid::isValid($submittedFile->getIdentifier())
                    && $submittedFile->getFileName() === self::TEXT_FILE_2_NAME
                    && $submittedFile->getFileSize() === filesize(self::TEXT_FILE_2_PATH)
                    && $submittedFile->getMimeType() === 'text/plain';
            }));
        $this->assertCount(0, $this->selectWhere($submission->getSubmittedFiles()->toArray(),
            function (SubmittedFile $submittedFile) {
                return $submittedFile->getFileAttributeName() === 'cv'
                    && Uuid::isValid($submittedFile->getIdentifier())
                    && $submittedFile->getFileName() === self::TEXT_FILE_NAME
                    && $submittedFile->getFileSize() === filesize(self::TEXT_FILE_PATH)
                    && $submittedFile->getMimeType() === 'text/plain';
            }));
    }
}
