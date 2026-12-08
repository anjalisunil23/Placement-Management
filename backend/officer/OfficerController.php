<?php



declare(strict_types=1);



namespace PMS\Officer;



use PMS\Middleware\RBACMiddleware;

use PMS\Models\ApplicationModel;

use PMS\Models\DriveModel;

use PMS\Models\NotificationModel;
use PMS\Models\RecommendationModel;
use PMS\Models\RecruitmentResultModel;
use PMS\Services\RecruitmentResultService;

use PMS\Models\StudentModel;

use PMS\Models\UserModel;

use PMS\Services\ApplicationWorkflowService;
use PMS\Services\NotificationService;
use PMS\Services\OfficerDataService;
use PMS\Services\PlacementOfficerContext;
use PMS\Services\SelfPlacementService;
use PMS\Services\AesLoginService;
use PMS\Services\AnalyticsService;
use PMS\Services\RecruitingService;
use PMS\Services\TrackingService;
use PMS\Services\ObjectStorageService;
use PMS\Services\PcaOfferLetterService;
use PMS\Services\VolunteerAssignmentService;

use PMS\Utils\DocumentHelper;

use PMS\Utils\Response;

use PMS\Utils\Security;

use PMS\Utils\Validator;



/**

 * Department-wise placement officers & admin — drives and application workflow.

 */

final class OfficerController

{

    /** GET /api/officer/profile */

    public function profile(): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);

        $staffProfile = (new \PMS\Models\StaffModel())->findByUserId((string) $user['_id']);
        $photoSource = $staffProfile ?? (is_array($ctx['profile'] ?? null) ? $ctx['profile'] : null);
        $photo = (new AesLoginService())->resolveProfilePhoto($photoSource, $user);
        $serializedUser = DocumentHelper::serialize($user) ?? [];
        $merged = (new AesLoginService())->applyAesSessionToUserFields(is_array($serializedUser) ? $serializedUser : []);
        $photoUrl = (string) ($photo['photoUrl'] ?? $merged['photoUrl'] ?? '');
        $userOut = is_array($serializedUser) ? $serializedUser : [];
        if ($photoUrl !== '') {
            $userOut['photoUrl'] = $photoUrl;
            $userOut['photo'] = $photo['photo'] ?? ['url' => $photoUrl, 'source' => 'aes'];
        }

        $deptDoc = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($deptDoc['code'] ?? '')));
        $deptName = trim((string) ($deptDoc['name'] ?? ''));
        $aesDeptId = trim((string) ($deptDoc['aesId'] ?? ''));
        $liteProfile = $this->isLiteProfileRequest();
        if (
            !$liteProfile
            && $deptCode !== ''
            && ctype_digit($deptCode)
            && ($deptName === '' || ctype_digit($deptName))
        ) {
            try {
                foreach ((new AesApiService())->listDepartments() as $row) {
                    if (trim((string) ($row['aesId'] ?? '')) !== $deptCode) {
                        continue;
                    }
                    $resolvedCode = strtoupper(trim((string) ($row['code'] ?? '')));
                    $resolvedName = trim((string) ($row['name'] ?? ''));
                    if ($resolvedCode !== '' && !ctype_digit($resolvedCode)) {
                        $deptCode = $resolvedCode;
                    }
                    if ($resolvedName !== '') {
                        $deptName = $resolvedName;
                    }
                    $aesDeptId = trim((string) ($row['aesId'] ?? '')) ?: $aesDeptId;
                    break;
                }
            } catch (\Throwable) {
                // Keep stored values when AES is unreachable.
            }
        }
        $deptOut = $deptDoc ? DocumentHelper::serialize($deptDoc) : null;
        if (is_array($deptOut)) {
            if ($deptCode !== '') {
                $deptOut['code'] = $deptCode;
            }
            if ($deptName !== '') {
                $deptOut['name'] = $deptName;
            }
            if ($aesDeptId !== '') {
                $deptOut['aesId'] = $aesDeptId;
            }
        }

        Response::success([

            'user'            => $userOut,

            'isAdmin'         => $ctx['isAdmin'],

            'department'      => $deptOut,

            'departmentCode'  => $deptCode,

            'departmentName'  => $deptName !== '' ? $deptName : $deptCode,

            'departmentId'    => $ctx['departmentId'],

            'departmentAesId' => $aesDeptId,

            'designation'     => $ctx['profile']['designation'] ?? null,

            'photoUrl'        => $photoUrl,

            'photo'           => $photo['photo'],

        ]);

    }



    /** POST /api/officer/drives */

    public function createDrive(): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);

        $input = !empty($_POST) ? $_POST : (json_decode(file_get_contents('php://input') ?: '{}', true) ?? []);



        $errors = Validator::validate($input, [

            'title'     => 'required',

            'companyId' => 'required',

            'type'      => 'required|in:exclusive,pooled,direct',

            'time'      => 'required',

        ]);

        if (!empty($errors)) {

            Response::error('Validation failed.', 422, $errors);

        }



        if (isset($input['eligibility']) && is_string($input['eligibility'])) {

            $input['eligibility'] = json_decode($input['eligibility'], true) ?? [];

        }

        if (isset($input['branches']) && is_string($input['branches'])) {

            $input['branches'] = json_decode($input['branches'], true) ?? [];

        }



        $input = PlacementOfficerContext::applyDepartmentToDriveInput($input, $ctx);

        $companyModel = new \PMS\Models\CompanyModel();
        $companyId = (string) ($input['companyId'] ?? '');
        if ($companyId === '' || !$companyModel->findById($companyId)) {
            Response::error('A valid registered company is required for this drive.', 422);
        }
        $dup = (new DriveModel())->findDuplicateDrive(
            $companyId,
            (string) ($input['title'] ?? ''),
            (string) ($input['date'] ?? ''),
            null,
            (string) ($input['departmentId'] ?? '')
        );
        if ($dup !== null) {
            Response::error(
                'A drive for this company, role, and date already exists for this department.',
                409,
                ['existingId' => (string) ($dup['_id'] ?? '')]
            );
        }

        if (isset($input['eligibility']) && is_array($input['eligibility'])) {
            $vacancyError = \PMS\Models\DriveModel::normalizeVacancyCount($input['eligibility']);
            if ($vacancyError !== null) {
                Response::error($vacancyError, 422);
            }
        }
        $uploadError = \PMS\Models\DriveModel::attachOptionalJdUpload($input);
        if ($uploadError !== null) {
            Response::error($uploadError, 400);
        }

        if (array_key_exists('selectionRounds', $input)) {
            $input['selectionRounds'] = DriveModel::normalizeSelectionRounds($input['selectionRounds']);
        }
        if (array_key_exists('roundProgression', $input)) {
            $input['roundProgression'] = DriveModel::normalizeRoundProgression($input['roundProgression']);
        }
        if (array_key_exists('applicationFields', $input)) {
            $input['applicationFields'] = DriveModel::normalizeApplicationFields($input['applicationFields']);
        }

        $id = (new DriveModel())->createDrive($input, (string) $user['_id']);

        if (\PMS\Models\DriveModel::initialStatus($input['status'] ?? '') !== 'draft') {
            $notifyUserIds = $ctx['isAdmin'] ? null : PlacementOfficerContext::userIdsInDepartment($ctx);

            (new NotificationService())->announceDrive($input['title'], $input['date'], $notifyUserIds);
        }

        Response::success(['id' => $id], 'Drive created.', 201);

    }



    /** GET /api/officer/drives */

    public function listDrives(): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);

        $driveModel = new DriveModel();



        if ($ctx['isAdmin']) {

            $drives = $driveModel->findAll([], 100);

        } else {

            $filter = PlacementOfficerContext::driveCollectionFilter($ctx);
            $candidates = $driveModel->findAll($filter, 100);
            $drives = array_values(array_filter(
                $candidates,
                static fn (array $drive): bool => PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)
            ));

        }

        // Placement officers do not see closed / past-deadline drives (admin does via /admin/drives).
        $drives = \PMS\Services\DriveLifecycle::filterForRole($drives, 'placement_officer');

        Response::success((new OfficerDataService())->enrichDrivesWithCompany($drives));

    }

    /** GET /api/officer/drives/{id}/non-applicants */
    public function listNonApplicants(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $limit = (int) ($_GET['limit'] ?? 300);
        Response::success(
            (new OfficerDataService())->listNonApplicantsForDrive($id, $scope['ctx'], $limit)
        );
    }

    /** GET /api/officer/drives/{id}/exceptions */
    public function listDriveExceptions(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success(
            (new \PMS\Services\DriveApplicationExceptionService())->listForDrive($id, $scope['ctx'])
        );
    }

    /** POST /api/officer/drives/{id}/exceptions — open drive for an already-placed student */
    public function grantDriveException(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $studentRef = trim((string) ($input['admissionNumber'] ?? $input['admno'] ?? $input['registerNumber'] ?? $input['studentId'] ?? $input['student'] ?? ''));
        $reason = trim((string) ($input['reason'] ?? ''));
        $expiresAt = isset($input['expiresAt']) ? (string) $input['expiresAt'] : null;

        $row = (new \PMS\Services\DriveApplicationExceptionService())->grantForDrive(
            $id,
            $studentRef,
            $reason,
            $scope['ctx'],
            (string) $scope['user']['_id'],
            $expiresAt
        );
        Response::success($row, 'Drive opened for this student. They can now apply through the portal.', 201);
    }

    /** POST /api/officer/drive-exceptions/{id}/revoke */
    public function revokeDriveException(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new \PMS\Services\DriveApplicationExceptionService())->revoke(
            $id,
            $scope['ctx'],
            (string) $scope['user']['_id']
        );
        Response::success(null, 'Drive exception revoked.');
    }

    /** POST /api/officer/drives/{id}/jd */
    public function uploadDriveJd(string $id): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $model = new DriveModel();
        $drive = $model->findById($id);
        if (!$drive) {
            Response::notFound('Drive not found.');
        }
        if (!$ctx['isAdmin'] && !PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)) {
            Response::forbidden('This drive is not for your department.');
        }
        $input = [];
        $uploadError = DriveModel::attachOptionalJdUpload($input);
        if ($uploadError !== null) {
            Response::error($uploadError, 400);
        }
        if (trim((string) ($input['jdFile'] ?? '')) === '') {
            Response::error('Choose a PDF, DOC, or DOCX file.', 422);
        }
        $model->update($id, [
            'jdFile' => $input['jdFile'],
            'jdFileName' => (string) ($input['jdFileName'] ?? ''),
        ]);
        Response::success(['jdFileName' => (string) ($input['jdFileName'] ?? '')], 'File uploaded.');
    }

    /** POST /api/officer/drives/{id}/shortlist-upload */
    public function uploadDriveShortlist(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $csvContent = '';
        if (isset($_FILES['csv']) && ($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $tmp = (string) ($_FILES['csv']['tmp_name'] ?? '');
            if ($tmp !== '' && is_readable($tmp)) {
                $csvContent = (string) file_get_contents($tmp);
            }
        } elseif (isset($_POST['csvText'])) {
            $csvContent = (string) $_POST['csvText'];
        }

        $registerList = (string) ($_POST['registerNumbers'] ?? '');
        $document = isset($_FILES['document']) ? $_FILES['document'] : null;

        $result = (new \PMS\Services\DriveShortlistService())->upload(
            $id,
            $scope['ctx'],
            (string) $scope['user']['_id'],
            is_array($document) ? $document : null,
            $csvContent,
            $registerList
        );

        $parts = [];
        if (!empty($result['documentSaved'])) {
            $parts[] = 'Shortlist document saved.';
        }
        if (!empty($result['updated'])) {
            $parts[] = (int) $result['updated'] . ' student(s) marked shortlisted.';
        }
        if (!empty($result['alreadyShortlisted'])) {
            $parts[] = (int) $result['alreadyShortlisted'] . ' already shortlisted.';
        }
        if ($parts === []) {
            $parts[] = 'Shortlist document saved.';
        }
        Response::success($result, implode(' ', $parts));
    }

    /** GET /api/officer/drives/{id}/shortlist-document */
    public function downloadDriveShortlistDocument(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $file = (new \PMS\Services\DriveShortlistService())->documentForDrive($id, $scope['ctx']);
        if ($file === null) {
            Response::notFound('No shortlist document uploaded for this drive.');
        }

        $storage = new ObjectStorageService();
        $mime = $storage->guessMime($file['filename']);
        try {
            $storage->streamWithFallback(
                $file['path'],
                $file['filename'],
                $mime,
                true,
                ObjectStorageService::FOLDER_SHORTLISTS
            );
        } catch (\Throwable) {
            Response::notFound('No shortlist document uploaded for this drive.');
        }
    }

    /** PUT /api/officer/drives/{id} */
    public function updateDrive(string $driveId): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $driveModel = new DriveModel();
        $drive = $driveModel->findById($driveId);
        if (!$drive) {
            Response::notFound('Drive not found.');
        }

        if (!$ctx['isAdmin'] && !PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)) {
            Response::forbidden('This drive is not for your department.');
        }

        $posted = !empty($_POST) ? $_POST : null;
        $input = is_array($posted) ? $posted : (json_decode(file_get_contents('php://input') ?: '{}', true) ?? []);
        if (isset($input['eligibility']) && is_string($input['eligibility'])) {
            $input['eligibility'] = json_decode($input['eligibility'], true) ?? [];
        }
        if (isset($input['branches']) && is_string($input['branches'])) {
            $decodedBranches = json_decode($input['branches'], true);
            if (is_array($decodedBranches)) {
                $input['branches'] = $decodedBranches;
            } else {
                $input['branches'] = array_values(array_filter(array_map('trim', explode(',', $input['branches']))));
            }
        }
        if (isset($input['eligibility']) && is_array($input['eligibility'])) {
            $vacancyError = \PMS\Models\DriveModel::normalizeVacancyCount($input['eligibility']);
            if ($vacancyError !== null) {
                Response::error($vacancyError, 422);
            }
        }
        $allowed = ['title','companyId','type','date','time','branches','eligibility','selectionRounds','roundProgression','applicationFields','tier','jdFile','jdFileName','status','departmentId'];
        $update = array_intersect_key($input, array_flip($allowed));
        if (isset($update['eligibility']) && is_array($update['eligibility'])) {
            $update['eligibility'] = array_merge($drive['eligibility'] ?? [], $update['eligibility']);
        }
        if (array_key_exists('selectionRounds', $update)) {
            $update['selectionRounds'] = DriveModel::normalizeSelectionRounds($update['selectionRounds']);
        }
        if (array_key_exists('roundProgression', $update)) {
            $update['roundProgression'] = DriveModel::normalizeRoundProgression($update['roundProgression']);
        }
        if (array_key_exists('applicationFields', $update)) {
            $update['applicationFields'] = DriveModel::normalizeApplicationFields($update['applicationFields']);
        }

        // For placement officers, keep drive scoped to their department
        if (!$ctx['isAdmin']) {
            $update = PlacementOfficerContext::applyDepartmentToDriveInput($update, $ctx);
        }

        $driveModel->update($driveId, $update);
        Response::success(null, 'Drive updated.');
    }

    /** DELETE /api/officer/drives/{id} */
    public function deleteDrive(string $driveId): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $driveModel = new DriveModel();
        $drive = $driveModel->findById($driveId);
        if (!$drive) {
            Response::notFound('Drive not found.');
        }

        if (!$ctx['isAdmin'] && !PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)) {
            Response::forbidden('This drive is not for your department.');
        }

        $driveModel->delete($driveId);
        Response::success(null, 'Drive deleted.');
    }



    /** POST /api/officer/drives/{id}/attendance */

    public function markAttendance(string $driveId): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);

        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];

        $errors = Validator::validate($input, [

            'studentId' => 'required',

            'present'   => 'required',

        ]);

        if (!empty($errors)) {

            Response::error('Validation failed.', 422, $errors);

        }



        PlacementOfficerContext::assertStudentInDepartment($input['studentId'], $ctx);



        $drive = (new DriveModel())->findById($driveId);

        if (!$drive) {

            Response::notFound('Drive not found.');

        }

        if (!PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)) {

            Response::forbidden('This drive is not for your department.');

        }



        (new DriveModel())->markAttendance($driveId, $input['studentId'], (bool) $input['present']);

        Response::success(null, 'Attendance updated.');

    }



    /** POST /api/officer/applications/{id}/approve */

    public function approveApplication(string $appId): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);

        $appModel = new ApplicationModel();

        $app = $appModel->findById($appId);

        if (!$app) {

            Response::notFound();

        }



        PlacementOfficerContext::assertStudentInDepartment((string) $app['studentId'], $ctx);



        (new ApplicationWorkflowService())->transition($appId, 'officer_approved', (string) $user['_id']);

        $student = (new StudentModel())->findById((string) ($app['studentId'] ?? ''));
        if ($student && !empty($student['userId'])) {
            (new NotificationService())->notifyApplicationUpdate(
                (string) $student['userId'],
                'Application Approved',
                'Your application has been approved by the placement officer and is moving forward in the pipeline.'
            );
        }

        Response::success(null, 'Application approved by placement officer.');

    }



    /** GET /api/officer/dashboard — ?lite=1 skips extended analytics */
    public function dashboard(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $lite = isset($_GET['lite']) && (string) $_GET['lite'] !== '0' && (string) $_GET['lite'] !== '';
        Response::success((new OfficerDataService())->dashboardStats($scope['ctx'], !$lite));
    }

    /** GET /api/officer/students */
    public function listStudents(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $query = trim((string) ($_GET['q'] ?? $_GET['search'] ?? ''));
        Response::success((new OfficerDataService())->listStudents($scope['ctx'], $query !== '' ? $query : null));
    }

    /** GET /api/officer/students/final-year — department final-year (registered / non-registered) */
    public function listFinalYearStudents(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        if (empty($scope['ctx']['isAdmin']) && empty($scope['ctx']['departmentId'])) {
            Response::forbidden('Your placement officer profile has no department assigned.');
        }
        $query = trim((string) ($_GET['q'] ?? $_GET['search'] ?? ''));
        Response::success(
            (new OfficerDataService())->listFinalYearStudentsForScope(
                $scope['ctx'],
                $query !== '' ? $query : null
            )
        );
    }

    /** GET /api/officer/students/placed — department placed students (current year) */
    public function listPlacedStudents(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        if (empty($scope['ctx']['isAdmin']) && empty($scope['ctx']['departmentId'])) {
            Response::forbidden('Your placement officer profile has no department assigned.');
        }
        $query = trim((string) ($_GET['q'] ?? $_GET['search'] ?? ''));
        Response::success(
            (new OfficerDataService())->listPlacedStudents(
                $scope['ctx'],
                $query !== '' ? $query : null
            )
        );
    }

    /** GET /api/officer/students/self-placement/pending — department pending self-placement reviews */
    public function listPendingSelfPlacements(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        if (empty($scope['ctx']['isAdmin']) && empty($scope['ctx']['departmentId'])) {
            Response::forbidden('Your placement officer profile has no department assigned.');
        }
        $query = trim((string) ($_GET['q'] ?? $_GET['search'] ?? ''));
        Response::success(
            (new OfficerDataService())->listPendingSelfPlacements(
                $scope['ctx'],
                $query !== '' ? $query : null
            )
        );
    }

    /** GET /api/officer/students/{id}/profile */
    public function studentProfile(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $register = trim((string) ($_GET['registerNumber'] ?? ''));
        Response::success((new OfficerDataService())->getStudentOverview(
            $studentId,
            $scope['ctx'],
            'officer',
            $register !== '' ? $register : null
        ));
    }

    /** GET /api/officer/students/{id}/qualifications */
    public function studentQualifications(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $register = trim((string) ($_GET['registerNumber'] ?? ''));
        Response::success((new OfficerDataService())->getEducationQualifications(
            $studentId,
            $scope['ctx'],
            $register !== '' ? $register : null
        ));
    }

    /** GET /api/officer/students/{id}/photo */
    public function studentPhoto(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->streamStudentPhoto($studentId, $scope['ctx']);
    }

    /** GET /api/officer/students/{id}/pipeline */
    public function studentPipeline(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success((new OfficerDataService())->studentPipelineForScope($studentId, $scope['ctx']));
    }

    /** GET /api/officer/students/{id}/self-placement */
    public function getSelfPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success((new SelfPlacementService())->getReport($studentId, $scope['ctx']));
    }

    /** POST /api/officer/students/{id}/self-placement — record self-placement and mark placed */
    public function createSelfPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = !empty($_POST) ? $_POST : (json_decode(file_get_contents('php://input') ?: '{}', true) ?? []);
        $result = (new SelfPlacementService())->createForStudent($studentId, $scope['ctx'], $scope['user'], is_array($input) ? $input : []);
        Response::success($result, 'Self-placement recorded and student marked as placed.', 201);
    }

    /** GET /api/officer/students/{id}/self-placement/offer-letter */
    public function downloadSelfPlacementOfferLetter(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new SelfPlacementService())->streamOfferLetter($studentId, $scope['ctx']);
    }

    /** GET /api/officer/students/{id}/self-placement/company-id */
    public function downloadSelfPlacementCompanyId(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new SelfPlacementService())->streamCompanyIdDoc($studentId, $scope['ctx']);
    }

    /** GET /api/officer/students/{id}/self-placement/salary-slip */
    public function downloadSelfPlacementSalarySlip(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new SelfPlacementService())->streamSalarySlip($studentId, $scope['ctx']);
    }

    /** POST /api/officer/students/{id}/self-placement/approve */
    public function approveSelfPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $result = (new SelfPlacementService())->approve($studentId, $scope['ctx'], $scope['user']);
        Response::success($result, 'Placement verified and student marked as placed.');
    }

    /** POST /api/officer/students/{id}/self-placement/reject */
    public function rejectSelfPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $reason = trim((string) ($input['reason'] ?? ''));
        $result = (new SelfPlacementService())->reject($studentId, $scope['ctx'], $scope['user'], $reason);
        Response::success($result, 'Placement report rejected.');
    }

    /** GET /api/officer/job-posts/pending */
    public function listPendingJobPosts(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        Response::success((new \PMS\Services\JobPostApprovalService())->listPending($ctx));
    }

    /** POST /api/officer/job-posts/{id}/approve */
    public function approveJobPost(string $id): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $departmentId = trim((string) ($input['departmentId'] ?? ''));
        $result = (new \PMS\Services\JobPostApprovalService())->approve(
            $id,
            $user,
            $ctx,
            $departmentId !== '' ? $departmentId : null
        );
        Response::success($result, 'Job post approved and published as a drive.');
    }

    /** POST /api/officer/job-posts/{id}/reject */
    public function rejectJobPost(string $id): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $reason = trim((string) ($input['reason'] ?? ''));
        $result = (new \PMS\Services\JobPostApprovalService())->reject($id, $user, $ctx, $reason);
        Response::success($result, 'Job post rejected.');
    }

    /** DELETE /api/officer/job-posts/{id} */
    public function deleteJobPost(string $id): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        $result = (new \PMS\Services\JobPostApprovalService())->delete($id, $ctx);
        Response::success($result, 'Job post deleted.');
    }

    /** GET /api/officer/applications */
    public function listApplications(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $filter = [];
        if (!empty($_GET['status'])) {
            $filter['status'] = $_GET['status'];
        }
        if (!empty($_GET['driveId'])) {
            $driveOid = Security::toObjectId((string) $_GET['driveId']);
            if ($driveOid) {
                $filter['driveId'] = $driveOid;
            }
        }
        Response::success((new OfficerDataService())->listApplications($scope['ctx'], $filter));
    }

    /** GET /api/officer/resumes/pending */
    public function listPendingResumes(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success((new OfficerDataService())->listPendingResumes($scope['ctx']));
    }

    /** GET /api/officer/resumes */
    public function listResumes(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success((new OfficerDataService())->listResumeQueue($scope['ctx']));
    }

    /** GET /api/officer/students/{id}/resume */
    public function downloadStudentResume(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->streamStudentResume($studentId, $scope['ctx']);
    }

    /** POST /api/officer/students/{id}/verify-resume */
    public function verifyResume(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        PlacementOfficerContext::assertStudentInDepartment($studentId, $scope['ctx']);

        $model = new StudentModel();
        $student = $model->findById($studentId);
        if (!$student) {
            Response::notFound('Student not found.');
        }

        $resume = $student['resume'] ?? [];
        $resume['verified'] = true;
        $model->update($studentId, ['resume' => $resume]);
        (new ApplicationWorkflowService())->onResumeVerified($studentId, (string) $scope['user']['_id']);

        $userId = (string) ($student['userId'] ?? '');
        if ($userId) {
            (new NotificationService())->notifyUser(
                $userId,
                'resume_verified',
                'Resume Verified',
                'Your resume has been verified. Your application will proceed to placement officer review.'
            );
        }
        Response::success(null, 'Resume verified.');
    }

    /** GET /api/officer/results */
    public function listResults(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $filter = (new OfficerDataService())->resultFilterFromRequest();
        Response::success((new OfficerDataService())->listResults($scope['ctx'], $filter));
    }

    /** POST /api/officer/results */
    public function upsertResult(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $errors = Validator::validate($input, [
            'studentName'    => 'required|min:2',
            'registerNumber' => 'required',
            'company'        => 'required',
            'role'           => 'required',
            'status'         => 'required|in:selected,rejected',
        ]);
        if (!empty($errors)) {
            Response::error('Validation failed.', 422, $errors);
        }

        (new OfficerDataService())->assertResultRegisterInScope((string) $input['registerNumber'], $scope['ctx']);
        if (!$scope['ctx']['isAdmin'] && !empty($scope['ctx']['departmentId'])) {
            $input['departmentId'] = $scope['ctx']['departmentId'];
        }

        try {
            $id = (new RecruitmentResultModel())->upsertByRegisterCompany($input);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }

        (new RecruitmentResultService())->syncAfterSave($input, $id, (string) $scope['user']['_id']);
        Response::success(['id' => $id], 'Result saved.');
    }

    /** DELETE /api/officer/results/{id} */
    public function deleteResult(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $result = (new RecruitmentResultModel())->findById($id);
        if (!$result) {
            Response::notFound();
        }
        if (!$scope['ctx']['isAdmin']) {
            (new OfficerDataService())->assertResultRegisterInScope(
                (string) ($result['registerNumber'] ?? ''),
                $scope['ctx']
            );
        }
        if (!(new RecruitmentResultModel())->delete($id)) {
            Response::notFound();
        }
        Response::success(null, 'Result deleted.');
    }

    /** GET /api/officer/analytics */
    public function analytics(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $deptId = $scope['ctx']['isAdmin'] ? null : $scope['ctx']['departmentId'];
        Response::success((new AnalyticsService())->getDashboardAnalytics($deptId));
    }

    /** POST /api/officer/applications/{id}/reject */
    public function rejectApplication(string $appId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->assertApplicationInScope($appId, $scope['ctx']);
        $app = (new ApplicationModel())->findById($appId);
        (new ApplicationWorkflowService())->transition($appId, 'rejected', (string) $scope['user']['_id']);
        if ($app) {
            $student = (new StudentModel())->findById((string) ($app['studentId'] ?? ''));
            if ($student && !empty($student['userId'])) {
                (new NotificationService())->notifyApplicationUpdate(
                    (string) $student['userId'],
                    'Application Rejected',
                    'Your application was rejected by the placement officer. Contact the placement cell for details.'
                );
            }
        }
        Response::success(null, 'Application rejected.');
    }

    /** POST /api/officer/applications/{id}/shortlist — mark applicant shortlisted from All applicants */
    public function shortlistApplication(string $appId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $app = (new OfficerDataService())->assertApplicationInScope($appId, $scope['ctx']);
        $current = (string) ($app['status'] ?? 'applied');
        if (in_array($current, ['shortlisted', 'selected'], true)) {
            Response::success(null, 'Already shortlisted.');
            return;
        }
        (new ApplicationWorkflowService())->transition(
            $appId,
            'shortlisted',
            (string) $scope['user']['_id'],
            'Shortlisted by campus placement staff'
        );
        $student = (new StudentModel())->findById((string) ($app['studentId'] ?? ''));
        if ($student && !empty($student['userId'])) {
            (new NotificationService())->notifyApplicationUpdate(
                (string) $student['userId'],
                'Shortlisted',
                'You have been shortlisted for a campus drive. Check your applications for details.'
            );
        }
        Response::success(null, 'Student shortlisted.');
    }

    /** POST /api/officer/applications/{id}/round-outcome */
    public function setApplicationRoundOutcome(string $appId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->assertApplicationInScope($appId, $scope['ctx']);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $order = (int) ($input['order'] ?? 0);
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if ($order < 1 || !in_array($status, ['waiting', 'selected', 'rejected'], true)) {
            Response::error('Round order and status (waiting|selected|rejected) are required.', 422);
        }
        $result = (new ApplicationModel())->upsertRoundOutcome(
            $appId,
            $order,
            $type,
            $status,
            (string) $scope['user']['_id']
        );
        if (!$result['ok']) {
            Response::error('Could not update round outcome.', 400);
        }
        Response::success([
            'roundOutcomes' => $result['roundOutcomes'],
            'status' => $result['status'],
        ], 'Round outcome saved.');
    }

    /** POST /api/officer/recommendations */
    public function createRecommendation(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        if (!empty($input['hrName']) || !empty($input['hrEmail']) || !empty($input['contactNumber']) || !empty($input['contactRole'])) {
            $input['contact'] = [
                'name'  => trim((string) ($input['hrName'] ?? $input['contact']['name'] ?? '')),
                'email' => trim((string) ($input['hrEmail'] ?? $input['contact']['email'] ?? '')),
                'phone' => trim((string) ($input['contactNumber'] ?? $input['contact']['phone'] ?? '')),
                'role'  => trim((string) ($input['contactRole'] ?? $input['contact']['role'] ?? '')),
            ];
        }
        if (!is_array($input['contact'] ?? null)) {
            $input['contact'] = ['name' => '', 'email' => '', 'phone' => '', 'role' => ''];
        }
        $input['category'] = $input['category'] ?? 'General';
        $input['reason'] = $input['reason'] ?? 'Referred by placement officer for campus recruitment.';
        $input['sourceRole'] = 'placement_officer';

        $errors = Validator::validate($input, [
            'companyName' => 'required',
        ]);
        if (!empty($errors)) {
            Response::error('Validation failed.', 422, $errors);
        }
        $contactErrors = Validator::validate($input['contact'] ?? [], [
            'name'  => 'required',
            'email' => 'required|email',
            'phone' => 'required|phone',
        ]);
        if (!empty($contactErrors)) {
            Response::error('Contact validation failed.', 422, $contactErrors);
        }

        $id = (new RecommendationModel())->createRecommendation((string) $user['_id'], $input);
        (new NotificationService())->notifyAdmins(
            'recommendation_update',
            'New placement officer company recommendation',
            (string) ($user['name'] ?? 'Placement officer') . ' recommended ' . (string) ($input['companyName'] ?? 'a company') . ' for campus recruitment.',
            ['recommendationId' => $id]
        );
        Response::success(['id' => $id], 'Company recommended.', 201);
    }

    /** GET /api/officer/applications/{id}/resume */
    public function downloadApplicationResume(string $appId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->streamApplicationResume($appId, $scope['ctx']);
    }

    /** GET /api/officer/applications/{id}/certificates/{index} */
    public function downloadApplicationCertificate(string $appId, string $index): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new OfficerDataService())->streamApplicationCertificate($appId, (int) $index, $scope['ctx']);
    }

    /** GET /api/officer/applications/pending */
    public function pendingApplications(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $filter = ['status' => ['$in' => ['applied', 'resume_verified']]];
        Response::success((new OfficerDataService())->listApplications($scope['ctx'], $filter));
    }



    /** POST /api/officer/users/{id}/approve — approve student registration */

    public function approveStudent(string $userId): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);



        $userModel = new UserModel();

        $target = $userModel->findById($userId);

        if (!$target || ($target['role'] ?? '') !== 'student') {

            Response::error('Only student accounts can be approved here.', 400);

        }



        PlacementOfficerContext::assertUserStudentInDepartment($userId, $ctx);



        $userModel->approveUser($userId);

        (new NotificationService())->notifyUser(

            $userId,

            'registration_approved',

            'Registration Approved',

            'Your student registration has been approved by the placement officer.'

        );

        Response::success(null, 'Student registration approved.');

    }



    /** GET /api/officer/students/pending */

    public function pendingStudents(): void

    {

        $user = RBACMiddleware::requirePlacementOfficer();

        $ctx = PlacementOfficerContext::resolve($user);



        if ($ctx['isAdmin']) {

            $users = (new UserModel())->findAll(['role' => 'student', 'approved' => false], 200);

            Response::success(DocumentHelper::serializeMany($users));

            return;

        }



        $deptUserIds = PlacementOfficerContext::userIdsInDepartment($ctx);

        if (empty($deptUserIds)) {

            Response::success([]);

            return;

        }



        $oids = array_values(array_filter(array_map(

            fn (string $id) => Security::toObjectId($id),

            $deptUserIds

        )));

        $users = (new UserModel())->findAll([

            'role'     => 'student',

            'approved' => false,

            '_id'      => ['$in' => $oids],

        ], 200);



        Response::success(DocumentHelper::serializeMany($users));

    }

    /** GET /api/officer/tracking */
    public function placementTracking(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $limit = isset($_GET['limit']) ? min(500, max(1, (int) $_GET['limit'])) : 100;
        Response::success((new TrackingService())->getOverviewForContext($scope['ctx'], $limit));
    }

    /** GET /api/officer/analytics/extended */
    public function extendedAnalytics(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $deptId = $scope['ctx']['isAdmin'] ? null : $scope['ctx']['departmentId'];
        Response::success((new AnalyticsService())->getExtendedAnalytics($deptId));
    }

    /** GET /api/officer/placement-console */
    public function placementConsole(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $deptId = $scope['ctx']['isAdmin'] ? null : $scope['ctx']['departmentId'];
        Response::success((new AnalyticsService())->getPlacementConsole($deptId));
    }

    /** GET /api/officer/recruiting — department snapshot; UI filters by branch / AES batch */
    public function recruitingOverview(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $scope['ctx'];
        $deptId = !empty($ctx['isAdmin']) ? null : ($ctx['departmentId'] ?? null);
        $filterCtx = null;
        if ($deptId) {
            $filterCtx = [
                'profile'      => is_array($ctx['profile'] ?? null) ? $ctx['profile'] : [],
                'departmentId' => $deptId,
                'department'   => $ctx['department'] ?? null,
            ];
        }
        $lite = isset($_GET['lite']) && (string) $_GET['lite'] !== '0' && (string) $_GET['lite'] !== '';
        Response::success((new RecruitingService())->getCampusOverview($deptId, $filterCtx, $lite));
    }

    /** GET /api/officer/placement-filters — same dropdowns as the staff placements grid */
    public function placementFilters(): void
    {
        @set_time_limit(max(30, (int) ($_ENV['STAFF_PLACEMENT_LIST_TIME_LIMIT'] ?? 60)));
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $program = trim((string) ($_GET['program'] ?? ''));
        $branch = trim((string) ($_GET['branch'] ?? ''));
        $studRole = strtolower(trim((string) ($_GET['studRole'] ?? 'all')));
        $registrySvc = new \PMS\Services\StaffPlacementRegistryService();
        $departmentId = trim((string) ($_GET['departmentId'] ?? ''));
        if ($departmentId === ''
            && empty($ctx['isAdmin'])
            && trim((string) ($ctx['departmentId'] ?? '')) !== '') {
            $departmentId = trim((string) $ctx['departmentId']);
        }
        $filterPayload = [
            'departmentId' => $departmentId,
            'program'      => $program,
            'branch'       => $branch,
            'studRole'     => $studRole !== '' ? $studRole : 'all',
        ];
        $filterCtx = $registrySvc->placementFilterContext($ctx, $filterPayload);
        $svc = new \PMS\Services\PlacementFilterService();
        $departmentSelected = $departmentId !== '';
        $lite = filter_var($_GET['lite'] ?? '0', FILTER_VALIDATE_BOOLEAN);
        if ($lite) {
            $payload = [];
            if ($program !== '') {
                $payload['batches'] = $svc->fetchBatchOptions($filterCtx, $program, $branch, false);
            } elseif ($departmentSelected) {
                $payload['programs'] = $svc->fetchProgramOptions($filterCtx);
            }
            Response::success(DocumentHelper::jsonSafe($payload));

            return;
        }
        Response::success(DocumentHelper::jsonSafe([
            'departments' => $registrySvc->departmentFilterOptions(),
            // UI "Branch" dropdown — programmes under the selected department (getDepartments / AES).
            'programs' => $departmentSelected ? $svc->fetchProgramOptions($filterCtx) : [],
            'branches' => $program !== '' ? $svc->fetchBranchOptions($filterCtx, $program) : [],
            'batches'  => $program !== '' ? $svc->fetchBatchOptions($filterCtx, $program, $branch, false) : [],
            'assignedClassBatches' => \PMS\Services\StaffContext::assignedClassBatches($filterCtx),
            'scope'    => $registrySvc->resolvedRegistryScope($ctx, $filterPayload),
        ]));
    }

    /** GET /api/officer/placements-higher-education — same student_placements grid as staff */
    public function placementsHigherEducation(): void
    {
        @set_time_limit(max(60, (int) ($_ENV['STAFF_PLACEMENT_LIST_TIME_LIMIT'] ?? 90)));
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $departmentId = trim((string) ($_GET['departmentId'] ?? ''));
        if ($departmentId === ''
            && empty($ctx['isAdmin'])
            && trim((string) ($ctx['departmentId'] ?? '')) !== '') {
            $departmentId = trim((string) $ctx['departmentId']);
        }
        $filters = [
            'departmentId' => $departmentId,
            'program'      => (string) ($_GET['program'] ?? ''),
            'branch'       => (string) ($_GET['branch'] ?? ''),
            'batch'        => (string) ($_GET['batch'] ?? ''),
            'studRole'     => (string) ($_GET['studRole'] ?? 'all'),
            'type'         => (string) ($_GET['type'] ?? ''),
            'q'            => (string) ($_GET['q'] ?? $_GET['search'] ?? ''),
            'omitFilterOptions' => filter_var($_GET['omitFilters'] ?? '1', FILTER_VALIDATE_BOOLEAN),
        ];
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->list($ctx, $filters)
        ));
    }

    /** PUT /api/officer/students/{id}/placement — save into student_placement_details */
    public function updateStudentPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        if (!is_array($input)) {
            $input = [];
        }
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->updatePlacement($ctx, $studentId, $input)
        ), 'Placement details updated.');
    }

    /** DELETE /api/officer/students/{id}/placement */
    public function deleteStudentPlacement(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->deletePlacement($ctx, $studentId)
        ), 'Placement details deleted.');
    }

    /** POST /api/officer/students/{id}/placement/entries */
    public function addStudentPlacementEntry(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        if (!is_array($input)) {
            $input = [];
        }
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->addPlacementEntry($ctx, $studentId, $input)
        ), 'Placement entry added.');
    }

    /** GET /api/officer/students/{id}/placement/entries */
    public function listStudentPlacementEntries(string $studentId): void
    {
        (new OfficerDataService())->requireScope();
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->listPlacementEntries($studentId)
        ));
    }

    /** POST /api/officer/students/{id}/placement/offer-letter */
    public function uploadPlacementOfferLetter(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\StaffPlacementRegistryService())->uploadOfferLetter($ctx, $studentId)
        ), 'Offer letter uploaded.');
    }

    /** GET /api/officer/students/{id}/placement/offer-letter */
    public function downloadPlacementOfferLetter(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        (new \PMS\Services\StaffPlacementRegistryService())->downloadOfferLetter($ctx, $studentId);
    }

    /** GET /api/officer/offer-letter-followup — placed students missing offer letters */
    public function offerLetterFollowUp(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $filters = [
            'departmentId' => (string) ($_GET['departmentId'] ?? ''),
            'batch' => (string) ($_GET['batch'] ?? ''),
            'company' => (string) ($_GET['company'] ?? ''),
            'studRole' => (string) ($_GET['studRole'] ?? 'all'),
            'offerLetterStatus' => (string) ($_GET['offerLetterStatus'] ?? $_GET['status'] ?? 'follow_up'),
            'q' => (string) ($_GET['q'] ?? $_GET['search'] ?? ''),
        ];
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\OfferLetterFollowUpService())->list($ctx, $filters)
        ));
    }

    /** PUT /api/officer/students/{id}/offer-letter-followup */
    public function recordOfferLetterFollowUp(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\OfferLetterFollowUpService())->recordFollowUp($studentId, $ctx, is_array($input) ? $input : [])
        ), 'Follow-up recorded.');
    }

    /** PUT /api/officer/students/{id}/offer-letter-exception */
    public function recordOfferLetterException(string $studentId): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $ctx = $this->staffLikeFilterCtx($scope['ctx']);
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        Response::success(DocumentHelper::jsonSafe(
            (new \PMS\Services\OfferLetterFollowUpService())->recordConfidentialityException(
                $studentId,
                $ctx,
                is_array($input) ? $input : []
            )
        ), 'Confidentiality exception recorded.');
    }

    /**
     * Staff-shaped read context. Admin is campus-wide; a placement officer stays on their department.
     *
     * @param array<string, mixed> $officerCtx
     * @return array<string, mixed>
     */
    private function staffLikeFilterCtx(array $officerCtx): array
    {
        $isAdmin = !empty($officerCtx['isAdmin']);
        $deptId = trim((string) ($officerCtx['departmentId'] ?? ''));
        if (!$isAdmin && $deptId === '') {
            Response::forbidden('Your placement officer profile has no department assigned.');
        }

        return [
            'profile'      => is_array($officerCtx['profile'] ?? null) ? $officerCtx['profile'] : [],
            'departmentId' => $isAdmin ? '' : $deptId,
            'department'   => $isAdmin ? null : (is_array($officerCtx['department'] ?? null) ? $officerCtx['department'] : null),
            'isAdmin'      => $isAdmin,
            'campusWide'   => $isAdmin,
        ];
    }

    /** GET /api/officer/notifications */
    public function notifications(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $notifs = (new NotificationModel())->findByUser((string) $user['_id']);
        Response::success(DocumentHelper::serializeMany($notifs));
    }

    /** POST /api/officer/notifications/{id}/read */
    public function markNotificationRead(string $id): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $notif = (new NotificationModel())->findById($id);
        if (!$notif || (string) ($notif['userId'] ?? '') !== (string) $user['_id']) {
            Response::notFound();
        }
        (new NotificationModel())->markRead($id);
        Response::success(null, 'Notification marked as read.');
    }

    /** POST /api/officer/notifications/read-all */
    public function markAllNotificationsRead(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $count = (new NotificationModel())->markAllRead((string) $user['_id']);
        Response::success(['updated' => $count], 'All notifications marked as read.');
    }

    /** POST /api/officer/notifications/delete-selected */
    public function deleteSelectedNotifications(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
        $ids = array_values(array_filter(array_map(static fn ($id) => trim((string) $id), $ids)));
        if ($ids === []) {
            Response::error('Select at least one notification to delete.', 422);
        }
        $count = (new NotificationModel())->deleteOwned((string) $user['_id'], $ids);
        Response::success(['deleted' => $count], $count === 1 ? 'Notification deleted.' : "{$count} notifications deleted.");
    }

    /** POST /api/officer/notifications/delete-all */
    public function deleteAllNotifications(): void
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $readOnly = !array_key_exists('readOnly', $input) || filter_var($input['readOnly'], FILTER_VALIDATE_BOOL);
        $count = (new NotificationModel())->deleteAllForUser((string) $user['_id'], $readOnly);
        Response::success(
            ['deleted' => $count],
            $readOnly ? 'All read notifications deleted.' : 'All notifications deleted.'
        );
    }

    /**
     * GET /api/officer/department-staff
     * HOD only — staff in their department who can be assigned as placement officer.
     */
    public function listDepartmentStaff(): void
    {
        $user = $this->requireHod();
        $ctx = PlacementOfficerContext::resolve($user);
        $deptId = (string) ($ctx['departmentId'] ?? '');
        if ($deptId === '') {
            Response::error('Your department is not set. Contact admin.', 422);
        }
        $svc = new \PMS\Services\DepartmentPoAssignmentService();
        Response::success([
            'department' => $svc->currentForDepartment($deptId),
            'staff'      => $svc->listAssignableStaff($deptId, (string) ($user['_id'] ?? '')),
        ]);
    }

    /**
     * GET /api/officer/department-placement-officer
     * HOD only — current assigned PO for their department.
     */
    public function getDepartmentPlacementOfficer(): void
    {
        $user = $this->requireHod();
        $ctx = PlacementOfficerContext::resolve($user);
        $deptId = (string) ($ctx['departmentId'] ?? '');
        if ($deptId === '') {
            Response::error('Your department is not set. Contact admin.', 422);
        }
        Response::success((new \PMS\Services\DepartmentPoAssignmentService())->currentForDepartment($deptId));
    }

    /**
     * PUT /api/officer/department-placement-officer
     * HOD only — assign another staff member as placement officer for their department.
     * Body: { userId } or { userIds: string[] }
     */
    public function assignDepartmentPlacementOfficer(): void
    {
        $user = $this->requireHod();
        $ctx = PlacementOfficerContext::resolve($user);
        $deptId = (string) ($ctx['departmentId'] ?? '');
        if ($deptId === '') {
            Response::error('Your department is not set. Contact admin.', 422);
        }

        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $userIds = [];
        if (!empty($input['userIds']) && is_array($input['userIds'])) {
            foreach ($input['userIds'] as $raw) {
                $uid = trim((string) $raw);
                if ($uid !== '') {
                    $userIds[] = $uid;
                }
            }
        }
        $single = trim((string) ($input['userId'] ?? ''));
        if ($single !== '') {
            $userIds[] = $single;
        }
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            Response::error('userId or userIds is required.', 422);
        }

        $hodId = (string) Security::toObjectId((string) ($user['_id'] ?? ''));
        $userIds = array_values(array_filter(
            $userIds,
            static fn (string $uid): bool => (string) Security::toObjectId($uid) !== $hodId
        ));
        if ($userIds === []) {
            Response::error('You already have placement officer access as HOD. Assign other staff members.', 422);
        }

        $designation = isset($input['designation']) ? (string) $input['designation'] : null;
        $svc = new \PMS\Services\DepartmentPoAssignmentService();

        try {
            $result = count($userIds) > 1
                ? $svc->assignMany($deptId, $userIds, $designation)
                : null;
            if ($result === null) {
                $svc->assign($deptId, $userIds[0], $designation);
                $result = ['added' => 1, 'errors' => []];
            }
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }

        $added = (int) ($result['added'] ?? 0);
        $errCount = count($result['errors'] ?? []);
        $msg = $added === 1
            ? 'Placement officer added. They will see the placement officer dashboard after signing in again.'
            : "{$added} placement officers added.";
        if ($errCount > 0) {
            $msg .= " {$errCount} could not be assigned.";
        }

        $payload = $svc->currentForDepartment($deptId);
        $payload['assignResult'] = $result;

        Response::success($payload, $msg);
    }

    /**
     * DELETE /api/officer/department-placement-officer
     * HOD only — remove the assigned department placement officer (HOD keeps PO access).
     */
    public function unassignDepartmentPlacementOfficer(): void
    {
        $user = $this->requireHod();
        $ctx = PlacementOfficerContext::resolve($user);
        $deptId = (string) ($ctx['departmentId'] ?? '');
        if ($deptId === '') {
            Response::error('Your department is not set. Contact admin.', 422);
        }

        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $userId = trim((string) ($input['userId'] ?? $_GET['userId'] ?? ''));
        if ($userId === '') {
            Response::error('userId is required.', 422);
        }

        try {
            (new \PMS\Services\DepartmentPoAssignmentService())->unassign($deptId, $userId);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }

        Response::success(
            (new \PMS\Services\DepartmentPoAssignmentService())->currentForDepartment($deptId),
            'Placement officer unassigned. You retain placement officer access as HOD.'
        );
    }

    /** @return array<string, mixed> */
    private function requireHod(): array
    {
        $user = \PMS\Middleware\AuthMiddleware::authenticate();
        if (!\PMS\Middleware\AuthMiddleware::isHod($user)) {
            Response::forbidden('Only the Head of Department can assign a department placement officer.');
        }
        return $user;
    }

    /** GET /api/officer/volunteers */
    public function listVolunteers(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        if (!empty($scope['ctx']['isAdmin'])) {
            Response::forbidden('Use User Management → Placement representatives to view all representatives.');
        }
        if (empty($scope['ctx']['departmentId'])) {
            Response::forbidden('Your placement officer profile has no department assigned.');
        }
        Response::success((new VolunteerAssignmentService())->listForContext($scope['ctx']));
    }

    /** POST /api/officer/volunteers */
    public function assignVolunteer(): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $studentId = (string) ($input['studentId'] ?? '');
        if ($studentId === '') {
            Response::error('studentId is required.', 422);
        }
        $notes = isset($input['notes']) ? (string) $input['notes'] : null;
        $row = (new VolunteerAssignmentService())->assign(
            $scope['ctx'],
            $studentId,
            (string) ($scope['user']['_id'] ?? ''),
            $notes
        );
        Response::success($row, 'Placement representative assigned.');
    }

    /** DELETE /api/officer/volunteers/{id} */
    public function removeVolunteer(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        (new VolunteerAssignmentService())->remove(
            $scope['ctx'],
            $id,
            (string) ($scope['user']['_id'] ?? '')
        );
        Response::success(null, 'Placement representative removed.');
    }

    /** GET /api/officer/volunteers/{id}/offer-letter */
    public function getVolunteerOfferLetter(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success((new PcaOfferLetterService())->getForOfficer($scope['ctx'], $id));
    }

    /** PUT /api/officer/volunteers/{id}/offer-letter */
    public function saveVolunteerOfferLetter(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        Response::success(
            (new PcaOfferLetterService())->saveDraft($scope['ctx'], $id, $input, (string) ($scope['user']['_id'] ?? '')),
            'Offer letter saved.'
        );
    }

    /** POST /api/officer/volunteers/{id}/offer-letter/publish */
    public function publishVolunteerOfferLetter(string $id): void
    {
        $scope = (new OfficerDataService())->requireScope();
        Response::success(
            (new PcaOfferLetterService())->publish($scope['ctx'], $id, (string) ($scope['user']['_id'] ?? '')),
            'Offer letter published. The student can now view and download it.'
        );
    }

    private function isLiteProfileRequest(): bool
    {
        $lite = $_GET['lite'] ?? $_SERVER['HTTP_X_PROFILE_LITE'] ?? '';
        if ($lite === '' || $lite === '0' || $lite === 'false') {
            return false;
        }

        return true;
    }

}


