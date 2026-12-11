<?php

declare(strict_types=1);

namespace Dbp\Relay\FormalizeBundle\Rest;

use Dbp\Relay\CoreBundle\Exception\ApiError;
use Dbp\Relay\CoreBundle\Rest\Tools;
use Dbp\Relay\FormalizeBundle\Authorization\AuthorizationService;
use Dbp\Relay\FormalizeBundle\Entity\Submission;
use Dbp\Relay\FormalizeBundle\Service\FormalizeService;
use Dbp\Relay\FormalizeBundle\Service\SubmittedFileService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Lock\LockFactory;

#[AsController]
class PatchSubmissionController extends AbstractSubmissionController
{
    private const SUBMITTED_FILES_TO_DELETE_PARAMETER = 'submittedFiles';

    public function __construct(
        FormalizeService $formalizeService,
        SubmittedFileService $submittedFileService,
        AuthorizationService $authorizationService,
        private readonly LockFactory $lockFactory)
    {
        parent::__construct($formalizeService, $submittedFileService, $authorizationService);
    }

    /**
     * @throws ApiError
     */
    public function __invoke(string $identifier, Request $request): Submission
    {
        $this->requireAuthentication();

        // Use the canonical identifier if the API Platform provider has already loaded the submission.
        $providedSubmission = $request->attributes->get('data');
        if ($providedSubmission instanceof Submission) {
            $identifier = $providedSubmission->getIdentifier() ?? $identifier;
        }

        if (str_starts_with($request->headers->get('Content-Type') ?? '', 'multipart/form-data; boundary')) {
            $request = Tools::fixMultipartPatchRequest($request);
        }

        $lock = $this->lockFactory->createLock('formalize-submission-'.$identifier);
        $lock->acquire(true);

        try {
            return $this->patchSubmission($identifier, $request, $providedSubmission instanceof Submission);
        } finally {
            $lock->release();
        }
    }

    private function patchSubmission(string $identifier, Request $request, bool $checkReadAccess): Submission
    {
        // Reload after acquiring the lock; the provider may have cached the previous state.
        $submission = $this->formalizeService->getSubmissionByIdentifier($identifier, refresh: true);
        if ($checkReadAccess && !$this->authorizationService->isCurrentUserAuthorizedToReadSubmission($submission)) {
            throw ApiError::withDetails(Response::HTTP_FORBIDDEN, 'forbidden');
        }
        $this->assertIsAuthorizedToUpdateSubmission($submission);

        $previousSubmission = clone $submission;
        $parameters = $request->request->all();
        $this->updateSubmissionFromRequest($submission, $parameters, $request->files->all());

        if ($submittedFilesParameter = $parameters[self::SUBMITTED_FILES_TO_DELETE_PARAMETER] ?? null) {
            if (false === is_array($submittedFilesParameter)) {
                throw ApiError::withDetails(Response::HTTP_BAD_REQUEST, 'Invalid syntax: submittedFiles');
            }
            $submittedFilesToDelete = [];
            foreach ($submittedFilesParameter as $submittedFileIdentifier => $value) {
                if ($value !== 'null') {
                    throw ApiError::withDetails(Response::HTTP_BAD_REQUEST, 'Invalid syntax: submittedFiles');
                }
                $submittedFilesToDelete[] = $submittedFileIdentifier;
            }
            $this->submittedFileService->removeSubmittedFilesFromSubmission($submittedFilesToDelete, $submission);
        }

        return $this->formalizeService->updateSubmission($submission, $previousSubmission);
    }

    private function assertIsAuthorizedToUpdateSubmission(Submission $submission): void
    {
        if (false ===
            $this->authorizationService->isCurrentUserAuthorizedToUpdateSubmission($submission)) {
            throw ApiError::withDetails(Response::HTTP_FORBIDDEN, 'forbidden');
        }
    }
}
