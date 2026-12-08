<?php

declare(strict_types=1);

namespace PMS\Services;

use PMS\Middleware\AuthMiddleware;
use PMS\Middleware\RBACMiddleware;
use PMS\Models\ApplicationModel;
use PMS\Models\CompanyModel;
use PMS\Models\DepartmentModel;
use PMS\Models\DriveModel;
use PMS\Models\RecruitmentResultModel;
use PMS\Models\ResumeModel;
use PMS\Models\PlacementPolicySettingsModel;
use PMS\Models\StudentModel;
use PMS\Models\UserModel;
use PMS\Services\AesApiService;
use PMS\Services\AesLoginService;
use PMS\Utils\DocumentHelper;
use PMS\Utils\Response;
use PMS\Utils\Security;

/**
 * Department-scoped data access and enrichment for placement officers.
 */
final class OfficerDataService
{
    /** @var array<string, string> */
    private static array $placementNameCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $placementProfileCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private static array $aesDirectoryCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private static array $aesAlumniDirectoryCache = [];

    /** Clear in-request AES directory caches before a manual placement registry sync. */
    public static function clearPlacementSyncCaches(): void
    {
        self::$aesDirectoryCache = [];
        self::$aesAlumniDirectoryCache = [];
        AesApiService::clearSharedListCaches();
    }

    /**
     * @return array{user: array<string, mixed>, ctx: array<string, mixed>}
     */
    public function requireScope(): array
    {
        $user = RBACMiddleware::requirePlacementOfficer();
        $ctx = PlacementOfficerContext::resolve($user);
        return ['user' => $user, 'ctx' => $ctx];
    }

    /**
     * Placement officer/admin scope, or senior staff (rank &lt; 6) as campus-wide read-only viewer.
     *
     * @return array{user: array<string, mixed>, ctx: array<string, mixed>}
     */
    public function requireScopeOrViewer(): array
    {
        $user = AuthMiddleware::authenticate();
        $resolved = AuthMiddleware::resolvedRole($user);
        if (in_array($resolved, ['admin', 'placement_officer'], true)) {
            return [
                'user' => $user,
                'ctx'  => PlacementOfficerContext::resolve($user),
            ];
        }
        if (($user['role'] ?? '') === 'staff' && AuthMiddleware::canViewPlacementAdminData($user)) {
            $ctx = PlacementOfficerContext::resolve($user);
            // Campus-wide read access for reports (same breadth as admin list).
            $ctx['isAdmin'] = true;
            $ctx['readOnlyViewer'] = true;
            return ['user' => $user, 'ctx' => $ctx];
        }
        \PMS\Utils\Response::forbidden('You do not have permission to access this resource.');
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    public function applicationFilter(array $ctx, array $filter = []): array
    {
        if ($ctx['isAdmin']) {
            return $filter;
        }

        $studentIds = PlacementOfficerContext::studentIdsInDepartment($ctx);
        if ($studentIds === []) {
            return ['studentId' => ['$in' => []]];
        }

        $oids = array_values(array_filter(array_map(
            fn (string $id) => Security::toObjectId($id),
            $studentIds
        )));
        $filter['studentId'] = ['$in' => $oids];
        return $filter;
    }

    /**
     * @param array<int, array<string, mixed>> $apps
     * @return array<int, array<string, mixed>>
     */
    public function enrichApplications(array $apps): array
    {
        if ($apps === []) {
            return [];
        }

        $studentIds = [];
        $companyIds = [];
        $driveIds = [];
        foreach ($apps as $app) {
            $sid = trim((string) ($app['studentId'] ?? ''));
            $cid = trim((string) ($app['companyId'] ?? ''));
            $did = trim((string) ($app['driveId'] ?? ''));
            if ($sid !== '') {
                $studentIds[$sid] = true;
            }
            if ($cid !== '') {
                $companyIds[$cid] = true;
            }
            if ($did !== '') {
                $driveIds[$did] = true;
            }
        }

        $students = (new StudentModel())->findByIds(array_keys($studentIds));
        $userIds = [];
        $deptIds = [];
        foreach ($students as $student) {
            $uid = trim((string) ($student['userId'] ?? ''));
            $did = trim((string) ($student['departmentId'] ?? ''));
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
            if ($did !== '') {
                $deptIds[$did] = true;
            }
        }
        $users = (new UserModel())->findByIds(array_keys($userIds));
        $companies = (new CompanyModel())->findByIds(array_keys($companyIds));
        $drives = (new DriveModel())->findByIds(array_keys($driveIds));
        $departments = (new DepartmentModel())->findByIds(array_keys($deptIds));

        $rows = [];
        foreach ($apps as $app) {
            $studentId = trim((string) ($app['studentId'] ?? ''));
            $student = $studentId !== '' ? ($students[$studentId] ?? null) : null;
            $user = null;
            if (is_array($student)) {
                $uid = trim((string) ($student['userId'] ?? ''));
                $user = $uid !== '' ? ($users[$uid] ?? null) : null;
            }
            $companyId = trim((string) ($app['companyId'] ?? ''));
            $driveId = trim((string) ($app['driveId'] ?? ''));
            $company = $companyId !== '' ? ($companies[$companyId] ?? null) : null;
            $drive = $driveId !== '' ? ($drives[$driveId] ?? null) : null;
            $dept = null;
            if (is_array($student)) {
                $deptId = trim((string) ($student['departmentId'] ?? ''));
                $dept = $deptId !== '' ? ($departments[$deptId] ?? null) : null;
            }

            $status = $app['status'] ?? 'applied';
            $stage = match ($status) {
                'applied', 'resume_pending' => 'applied',
                'resume_verified' => 'resume_verification',
                'officer_approved' => 'approval',
                'company_review' => 'company_selection',
                'shortlisted' => 'shortlisted',
                'selected' => 'company_selection',
                'rejected' => 'rejected',
                default => $status,
            };

            $studentArr = is_array($student) ? $student : [];
            $appResume = is_array($app['resume'] ?? null) ? $app['resume'] : [];
            // List views: local snapshots only — never scan resume library / AES per row.
            $resumeFileMeta = $this->resumeMetaFromLocalSnapshots($app, $studentArr !== [] ? $studentArr : null);
            $resumePath = (string) ($resumeFileMeta['path'] ?? '');
            $resumeFile = (string) ($resumeFileMeta['filename'] ?? '');
            if ($resumeFile === '' && $resumePath !== '') {
                $resumeFile = basename(str_replace('\\', '/', $resumePath));
            }

            $companyName = (string) ($company['companyName'] ?? '');
            if ($companyName === '' && is_array($drive)) {
                $title = (string) ($drive['title'] ?? '');
                if (str_contains($title, '—')) {
                    $companyName = trim((string) (explode('—', $title, 2)[1] ?? ''));
                }
            }

            $personal = is_array($studentArr['personal'] ?? null) ? $studentArr['personal'] : [];
            $academic = is_array($studentArr['academic'] ?? null) ? $studentArr['academic'] : [];
            $userEmail = is_array($user) ? trim((string) ($user['email'] ?? '')) : '';
            $userPhone = is_array($user) ? trim((string) ($user['phone'] ?? '')) : '';
            $collegeEmail = trim((string) ($personal['collegeEmail'] ?? $userEmail));
            $personalEmail = trim((string) ($personal['personalEmail'] ?? ''));
            $email = $collegeEmail !== '' ? $collegeEmail : $personalEmail;
            $phone = trim((string) ($personal['phone'] ?? $userPhone));
            $cgpa = (float) ($academic['cgpa'] ?? 0);

            $studentName = $studentArr !== []
                ? $this->localStudentDisplayName($studentArr, is_array($user) ? $user : null)
                : '';

            $row = DocumentHelper::serialize($app) ?? [];
            $row['driveId'] = (string) ($app['driveId'] ?? '');
            $row['studentId'] = (string) ($app['studentId'] ?? '');
            $row['studentName'] = $studentName;
            $row['registerNumber'] = $studentArr !== [] ? (string) ($studentArr['registerNumber'] ?? '') : '';
            $row['department'] = is_array($dept) ? (string) ($dept['code'] ?? $dept['name'] ?? '') : '';
            $row['email'] = $email;
            $row['collegeEmail'] = $collegeEmail;
            $row['personalEmail'] = $personalEmail;
            $row['phone'] = $phone;
            $row['cgpa'] = $cgpa > 0 ? $cgpa : null;
            $row['company'] = $companyName;
            $row['role'] = is_array($drive) ? (string) ($drive['title'] ?? '') : '';
            $row['stage'] = $stage;
            $row['selectionRounds'] = is_array($drive)
                ? DriveModel::normalizeSelectionRounds($drive['selectionRounds'] ?? [])
                : [];
            $row['roundOutcomes'] = is_array($app['roundOutcomes'] ?? null)
                ? array_values($app['roundOutcomes'])
                : [];
            $row['timeline'] = is_array($app['timeline'] ?? null)
                ? array_values($app['timeline'])
                : [];
            $row['appliedAt'] = $row['createdAt'] ?? null;
            $row['resumeLabel'] = (string) ($appResume['label'] ?? '');
            $row['resumeFileName'] = $resumeFile;
            $row['resumePath'] = $resumePath;
            $row['hasResume'] = $resumePath !== '';
            $certs = is_array($app['certificates'] ?? null) ? $app['certificates'] : [];
            $row['certificateCount'] = count($certs);
            $row['certificates'] = [];
            foreach ($certs as $idx => $cert) {
                if (!is_array($cert)) {
                    continue;
                }
                $row['certificates'][] = [
                    'index'    => (int) $idx,
                    'fileName' => (string) ($cert['fileName'] ?? ''),
                    'label'    => (string) ($cert['label'] ?? pathinfo((string) ($cert['fileName'] ?? ''), PATHINFO_FILENAME)),
                ];
            }
            $customAnswers = is_array($app['customAnswers'] ?? null) ? $app['customAnswers'] : [];
            $row['customAnswers'] = [];
            foreach ($customAnswers as $answer) {
                if (!is_array($answer)) {
                    continue;
                }
                $title = trim((string) ($answer['title'] ?? ''));
                $value = trim((string) ($answer['value'] ?? ''));
                if ($title === '' && $value === '') {
                    continue;
                }
                $row['customAnswers'][] = [
                    'fieldId' => (string) ($answer['fieldId'] ?? ''),
                    'title'   => $title,
                    'value'   => $value,
                ];
            }
            $dob = trim((string) ($app['applicantDob'] ?? $personal['dob'] ?? ''));
            $row['applicantDob'] = $dob;
            $age = $app['applicantAge'] ?? null;
            if (($age === null || $age === '') && $dob !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
                try {
                    $born = new \DateTimeImmutable($dob);
                    $age = (int) $born->diff(new \DateTimeImmutable('today'))->y;
                } catch (\Throwable) {
                    $age = null;
                }
            }
            $row['applicantAge'] = is_numeric($age) ? (int) $age : null;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Fast resume meta for application list rows (no library / AES lookups).
     *
     * @param array<string, mixed> $app
     * @param array<string, mixed>|null $student
     * @return array{path: string, filename: string}
     */
    private function resumeMetaFromLocalSnapshots(array $app, ?array $student): array
    {
        $sources = [];
        if (is_array($app['resume'] ?? null)) {
            $sources[] = $app['resume'];
        }
        if (is_array($student) && is_array($student['resume'] ?? null)) {
            $sources[] = $student['resume'];
        }
        foreach ($sources as $src) {
            if (!is_array($src)) {
                continue;
            }
            $path = trim((string) ($src['path'] ?? ''));
            $storedName = basename(str_replace('\\', '/', trim((string) ($src['storedName'] ?? ''))));
            if ($path === '' && $storedName !== '') {
                try {
                    $path = (new ObjectStorageService())->uri(ObjectStorageService::FOLDER_RESUMES, $storedName);
                } catch (\Throwable) {
                    $path = '';
                }
            }
            if ($path === '') {
                continue;
            }
            $filename = trim((string) (
                $src['fileName']
                ?? $src['filename']
                ?? basename(str_replace('\\', '/', $path))
            ));

            return ['path' => $path, 'filename' => $filename !== '' ? $filename : 'resume.pdf'];
        }

        return ['path' => '', 'filename' => ''];
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $filter
     * @return array<int, array<string, mixed>>
     */
    public function listApplications(array $ctx, array $filter = []): array
    {
        $filter = $this->applicationFilter($ctx, $filter);
        if (isset($filter['studentId']['$in']) && $filter['studentId']['$in'] === []) {
            return [];
        }

        $apps = (new ApplicationModel())->findAll($filter, 500);
        return $this->enrichApplications($apps);
    }

    /**
     * Eligible students for a drive who have not submitted an application yet.
     *
     * @param array<string, mixed> $ctx
     * @return array{
     *   driveId: string,
     *   driveTitle: string,
     *   driveStatus: string,
     *   company: string,
     *   appliedCount: int,
     *   eligibleNotAppliedCount: int,
     *   returned: int,
     *   limit: int,
     *   students: array<int, array<string, mixed>>
     * }
     */
    public function listNonApplicantsForDrive(string $driveId, array $ctx, int $limit = 300): array
    {
        $limit = max(1, min(500, $limit));
        $drive = (new DriveModel())->findById($driveId);
        if (!$drive) {
            Response::notFound('Drive not found.');
        }
        if (!$ctx['isAdmin'] && !PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)) {
            Response::forbidden('This drive is not for your department.');
        }

        $apps = (new ApplicationModel())->findByDrive($driveId);
        $appliedIds = [];
        foreach ($apps as $app) {
            $sid = (string) ($app['studentId'] ?? '');
            if ($sid !== '') {
                $appliedIds[$sid] = true;
            }
        }

        $studentModel = new StudentModel();
        $userModel = new UserModel();
        $deptModel = new DepartmentModel();
        $engine = new EligibilityEngine();

        $departments = [];
        foreach ($deptModel->findAll([], 200) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        $companyName = '';
        $companyId = (string) ($drive['companyId'] ?? '');
        if ($companyId !== '') {
            $company = (new CompanyModel())->findById($companyId);
            $companyName = is_array($company) ? (string) ($company['companyName'] ?? '') : '';
        }
        if ($companyName === '') {
            $title = (string) ($drive['title'] ?? '');
            if (str_contains($title, '—')) {
                $companyName = trim((string) (explode('—', $title, 2)[0] ?? ''));
            }
        }

        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $students = $studentModel->findAll($filter, 1000);
        $nonApplicants = [];
        $eligibleCount = 0;

        foreach ($students as $student) {
            $sid = (string) ($student['_id'] ?? '');
            if ($sid === '' || isset($appliedIds[$sid])) {
                continue;
            }

            $userId = (string) ($student['userId'] ?? '');
            $deptId = (string) ($student['departmentId'] ?? '');
            $user = $userId !== '' ? $userModel->findById($userId) : null;
            $dept = $departments[$deptId] ?? null;
            $row = DocumentHelper::serialize($student) ?? [];
            $row = $this->enrichStudentListRow($row, $student, $user, false);
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : null;
            if (!$this->isPlacementStudentListCandidate($student, $user, $row, false)) {
                continue;
            }

            if (!$engine->driveVisibleToStudent($student, $drive)) {
                continue;
            }

            $check = $engine->checkStudentAgainstDrive($student, $drive, false);
            if (!($check['eligible'] ?? false)) {
                continue;
            }

            $eligibleCount++;
            if (count($nonApplicants) >= $limit) {
                continue;
            }

            $academic = is_array($student['academic'] ?? null) ? $student['academic'] : [];
            $personal = is_array($student['personal'] ?? null) ? $student['personal'] : [];
            $resume = is_array($student['resume'] ?? null) ? $student['resume'] : [];
            $chances = is_array($student['placementChances'] ?? null) ? $student['placementChances'] : [];

            $nonApplicants[] = [
                'studentId'         => $sid,
                'name'              => (string) ($row['displayName'] ?? ($user['name'] ?? '')),
                'registerNumber'    => (string) ($student['registerNumber'] ?? ''),
                'department'        => (string) ($dept['code'] ?? $dept['name'] ?? ''),
                'cgpa'              => (float) ($academic['cgpa'] ?? 0),
                'backlogs'          => (int) ($academic['backlogs'] ?? 0),
                'hasResume'         => $this->resumeFileForApplication([
                    'studentId' => $sid,
                    'resume' => [],
                ]) !== null,
                'placed'            => (bool) ($student['placed'] ?? false),
                'chancesRemaining'  => (int) ($chances['remaining'] ?? 0),
                'phone'             => (string) ($personal['phone'] ?? $row['phone'] ?? ''),
                'email'             => (string) ($row['collegeEmail'] ?? ($user['email'] ?? '')),
            ];
        }

        return [
            'driveId'                 => $driveId,
            'driveTitle'              => (string) ($drive['title'] ?? ''),
            'driveStatus'             => (string) ($drive['status'] ?? ''),
            'company'                 => $companyName,
            'appliedCount'            => count($appliedIds),
            'eligibleNotAppliedCount' => $eligibleCount,
            'returned'                => count($nonApplicants),
            'limit'                   => $limit,
            'students'                => $nonApplicants,
        ];
    }

    /**
     * Resolve stored path/URI for an application's resume (application snapshot or student profile).
     *
     * @param array<string, mixed> $app
     * @return array{path: string, filename: string}|null
     */
    public function resumeFileForApplication(array $app): ?array
    {
        $candidates = $this->resumeFileCandidates($app);

        return $candidates[0] ?? null;
    }

    /**
     * Ordered resume locations: application snapshot → student profile → resume library.
     *
     * @param array<string, mixed> $app
     * @return list<array{path: string, filename: string}>
     */
    public function resumeFileCandidates(array $app): array
    {
        $ref = trim((string) ($app['studentId'] ?? ''));
        $student = null;
        if ($ref !== '') {
            $student = $this->resolveStudentRef($ref);
            if ($student === null) {
                $student = (new StudentModel())->findById($ref);
            }
        }

        $canonicalStudentId = is_array($student) ? trim((string) ($student['_id'] ?? '')) : '';
        $userId = is_array($student) ? trim((string) ($student['userId'] ?? '')) : '';
        $studentResume = is_array($student['resume'] ?? null) ? $student['resume'] : [];
        $appResume = is_array($app['resume'] ?? null) ? $app['resume'] : [];

        $sources = [$appResume, $studentResume];
        $ownerIds = array_values(array_unique(array_filter([$canonicalStudentId, $ref], static fn ($v) => $v !== '')));
        $resumeModel = new ResumeModel();
        foreach ($ownerIds as $ownerId) {
            $library = $resumeModel->findPreferredForStudent($ownerId);
            if (is_array($library)) {
                $sources[] = $library;
            }
            foreach ($resumeModel->findByStudent($ownerId, 10) as $row) {
                if (is_array($row)) {
                    $sources[] = $row;
                }
            }
        }
        if ($userId !== '') {
            foreach ($resumeModel->findByUser($userId, 10) as $row) {
                if (is_array($row)) {
                    $sources[] = $row;
                }
            }
        }

        $out = [];
        $seen = [];
        $storage = new ObjectStorageService();

        foreach ($sources as $src) {
            if (!is_array($src)) {
                continue;
            }
            $path = trim((string) ($src['path'] ?? ''));
            $storedName = basename(str_replace('\\', '/', trim((string) ($src['storedName'] ?? ''))));
            $filename = trim((string) (
                $src['fileName']
                ?? $src['filename']
                ?? ($path !== '' ? basename(str_replace('\\', '/', $path)) : ($storedName !== '' ? $storedName : 'resume.pdf'))
            ));

            if ($path === '' && $storedName !== '') {
                $path = $storage->uri(ObjectStorageService::FOLDER_RESUMES, $storedName);
            }

            // Expand alternate storage keys for the same logical file.
            $pathVariants = [];
            if ($path !== '') {
                $pathVariants[] = $path;
                if (str_starts_with($path, 'uploads://')) {
                    $pathVariants[] = $storage->uri(ObjectStorageService::FOLDER_RESUMES, basename($path));
                }
                $normalized = str_replace('\\', '/', $path);
                if (!str_starts_with($normalized, 's3://') && !str_starts_with($normalized, '/') && !str_contains($normalized, '://')) {
                    // Bare key or filename saved without scheme.
                    $base = basename($normalized);
                    if ($base !== '') {
                        $pathVariants[] = $storage->uri(ObjectStorageService::FOLDER_RESUMES, $base);
                        if (str_contains($normalized, '/')) {
                            $pathVariants[] = 's3://' . $storage->bucket() . '/' . ltrim($normalized, '/');
                        }
                    }
                }
            }
            if ($storedName !== '') {
                $pathVariants[] = $storage->uri(ObjectStorageService::FOLDER_RESUMES, $storedName);
            }

            foreach (array_values(array_unique(array_filter($pathVariants))) as $candidatePath) {
                $key = strtolower($candidatePath);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [
                    'path' => $candidatePath,
                    'filename' => $filename !== '' ? $filename : 'resume.pdf',
                ];
            }
        }

        return $out;
    }

    /**
     * Stream application resume without officer department scope (caller must authorize).
     */
    public function streamApplicationResumeById(string $appId, bool $forceDownload = false): void
    {
        $app = (new ApplicationModel())->findById(trim($appId));
        if (!$app) {
            Response::notFound('Application not found.');
        }
        $this->streamResolvedApplicationResume($app, $forceDownload);
    }

    public function streamApplicationResume(string $appId, array $ctx): void
    {
        $app = $this->assertApplicationInScope($appId, $ctx);
        $this->streamResolvedApplicationResume($app, false);
    }

    /**
     * Stream application resume without officer-scope check (signed public report links).
     * Opens PDF inline in the browser when clicked from Excel.
     */
    public function streamApplicationResumeSigned(string $appId): void
    {
        $appId = trim($appId);
        $app = (new ApplicationModel())->findById($appId);
        if (!$app) {
            Response::notFound('Application not found for this resume link. Generate the report again.');
        }
        $this->streamResolvedApplicationResume($app, false);
    }

    /**
     * @param array<string, mixed> $app
     */
    private function streamResolvedApplicationResume(array $app, bool $forceDownload = false): void
    {
        $this->streamFirstAvailableResume(
            $this->resumeFileCandidates($app),
            $forceDownload,
            'Resume file not found for this application.'
        );
    }

    /**
     * Stream a certificate PDF attached to an application.
     *
     * @param array<string, mixed> $ctx
     */
    public function streamApplicationCertificate(string $appId, int $index, array $ctx): void
    {
        $app = $this->assertApplicationInScope($appId, $ctx);
        $certs = is_array($app['certificates'] ?? null) ? $app['certificates'] : [];
        if ($index < 0 || $index >= count($certs) || !is_array($certs[$index] ?? null)) {
            Response::notFound('Certificate not found for this application.');
        }
        $cert = $certs[$index];
        $path = trim((string) ($cert['path'] ?? ''));
        $filename = trim((string) ($cert['fileName'] ?? ''));
        if ($filename === '' && $path !== '') {
            $filename = basename($path);
        }
        if ($path === '') {
            Response::notFound('Certificate file not found for this application.');
        }
        if ($filename === '') {
            $filename = 'certificate.pdf';
        }

        $storage = new ObjectStorageService();
        $mime = $storage->guessMime($filename);
        try {
            $storage->streamWithFallback(
                $path,
                $filename,
                $mime,
                true,
                ObjectStorageService::FOLDER_CERTIFICATES
            );
        } catch (\Throwable) {
            Response::notFound('Certificate file not found for this application.');
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listStudents(array $ctx, ?string $query = null): array
    {
        if (!empty($ctx['staffScope'])) {
            $assigned = StaffContext::assignedClassBatches($ctx);
            if ($assigned !== []) {
                $merged = [];
                $seen = [];
                foreach ($assigned as $batchLabel) {
                    $batchLabel = trim((string) $batchLabel);
                    if ($batchLabel === '') {
                        continue;
                    }
                    $programme = $this->placementProgrammeCode($batchLabel);
                    if ($programme === '') {
                        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($batchLabel);
                    }
                    foreach ($this->listAesClassStudents($ctx, $programme, $batchLabel, true) as $row) {
                        $key = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
                        if ($key === '' || isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $merged[] = $row;
                    }
                }
                if ($merged !== []) {
                    return $this->filterStudentRows($merged, $query);
                }
            }
        }

        $aesRows = $this->listStudentsFromAesDirectory($ctx);
        if ($aesRows !== []) {
            return $this->filterStudentRows($aesRows, $query);
        }

        $studentModel = new StudentModel();
        $deptModel = new DepartmentModel();
        $userModel = new UserModel();

        $departments = [];
        foreach ($deptModel->findAll([], 200) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $students = $studentModel->findAll($filter, 500);
        $userIds = [];
        foreach ($students as $s) {
            $uid = trim((string) ($s['userId'] ?? ''));
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
        }
        $usersById = $userModel->findByIds(array_keys($userIds));

        $rows = [];
        foreach ($students as $s) {
            if (!empty($ctx['staffScope']) && !StaffContext::studentMatchesScope($s, $ctx)) {
                continue;
            }
            $userId = (string) ($s['userId'] ?? '');
            $deptId = (string) ($s['departmentId'] ?? '');
            $u = $userId !== '' ? ($usersById[$userId] ?? null) : null;
            $dept = $departments[$deptId] ?? null;

            $row = DocumentHelper::serialize($s) ?? [];
            // List views must stay local-only — AES-per-row freezes Students page load.
            $row = $this->enrichStudentListRow($row, $s, $u, false);
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : null;
            if (!$this->isPlacementStudentListCandidate($s, $u, $row, false)) {
                continue;
            }
            $rows[] = $row;
        }

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * Admin User Management — every campus student login account (users.role = student).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRegisteredStudentsForUserManagement(?string $query = null): array
    {
        $studentModel = new StudentModel();
        $deptModel = new DepartmentModel();
        $userModel = new UserModel();
        $policyModel = new PlacementPolicySettingsModel();

        $departments = [];
        foreach ($deptModel->findAll([], 400) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        $rows = [];
        foreach ($userModel->findAll(['role' => 'student'], 15000) as $user) {
            $userId = trim((string) ($user['_id'] ?? ''));
            if ($userId === '') {
                continue;
            }

            $s = $studentModel->findByUserId($userId) ?? ['userId' => $userId];
            $registration = $policyModel->registrationState($s);

            $deptId = (string) ($s['departmentId'] ?? '');
            $dept = $departments[$deptId] ?? null;
            $row = DocumentHelper::serialize($s) ?? [];
            $row = $this->enrichStudentListRow($row, $s, $user, false);
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : null;
            $row['policyRegistrationRequired'] = !empty($registration['policyRegistrationRequired']);
            $row['policyAccepted'] = !empty($registration['policyAccepted']);
            $row['placementPolicyAccepted'] = !empty($registration['placementPolicyAccepted']);
            $row['internshipPolicyAccepted'] = !empty($registration['internshipPolicyAccepted']);
            if (!$this->isPlacementStudentListCandidate($s, $user, $row, false)) {
                continue;
            }
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * Students marked placed=true in the local registry (current placement only).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listPlacedStudents(array $ctx, ?string $query = null): array
    {
        $studentModel = new StudentModel();
        $deptModel = new DepartmentModel();
        $userModel = new UserModel();

        $departments = [];
        foreach ($deptModel->findAll([], 200) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        // Admin: campus-wide. Officer: department. Staff CT/CoCT: assigned class only.
        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $filter['placed'] = true;

        $students = $studentModel->findAll($filter, 5000);
        $userIds = [];
        foreach ($students as $s) {
            $uid = trim((string) ($s['userId'] ?? ''));
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
        }
        $usersById = $userModel->findByIds(array_keys($userIds));

        // Class teachers / co-class teachers: only their assigned batches (not whole dept).
        $staffClassScoped = !empty($ctx['staffScope'])
            && StaffContext::assignedClassBatches($ctx) !== [];

        // Admin: every placed student campus-wide. Officer/staff: current calendar year only.
        $currentYearOnly = empty($ctx['isAdmin']);
        $currentYear = (int) date('Y');
        $rows = [];
        foreach ($students as $s) {
            if ($staffClassScoped) {
                // Prefer local classBatch; fall back to AES stud_class when unset.
                if (StaffContext::studentClassBatch($s) === '') {
                    $reg = strtoupper(trim((string) ($s['registerNumber'] ?? '')));
                    if ($reg !== '') {
                        $placement = $this->placementProfileForRegister($reg);
                        $aesBatch = trim((string) ($placement['stud_class'] ?? $placement['classBatch'] ?? ''));
                        if ($aesBatch !== '') {
                            $s['classBatch'] = $aesBatch;
                            $s['stud_class'] = $aesBatch;
                        }
                    }
                }
                if (!StaffContext::studentMatchesScope($s, $ctx)) {
                    continue;
                }
            }
            $userId = (string) ($s['userId'] ?? '');
            $deptId = (string) ($s['departmentId'] ?? '');
            $u = $userId !== '' ? ($usersById[$userId] ?? null) : null;
            $dept = $departments[$deptId] ?? null;

            $placement = is_array($s['placement'] ?? null) ? $s['placement'] : [];
            $company = trim((string) ($placement['company'] ?? $placement['companyName'] ?? ''));
            $role = trim((string) ($placement['role'] ?? $placement['jobRole'] ?? ''));
            $package = trim((string) ($placement['package'] ?? $placement['ctc'] ?? $placement['salary'] ?? ''));
            $placedAt = trim((string) (
                $placement['joinDate']
                ?? $placement['placedAt']
                ?? $placement['date']
                ?? $s['placedAt']
                ?? ''
            ));
            if ($currentYearOnly && ($placedAt === '' || !$this->isPlacementInYear($placedAt, $currentYear))) {
                continue;
            }

            $row = DocumentHelper::serialize($s) ?? [];
            $row = $this->enrichStudentListRow($row, $s, $u, false);
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : null;

            $row['placed'] = true;
            $row['placement'] = [
                'company'  => $company,
                'role'     => $role,
                'package'  => $package,
                'placedAt' => $placedAt,
            ];
            $row['placementCompany'] = $company;
            $row['placementRole'] = $role;
            $row['placementPackage'] = $package;
            $row['placedAt'] = $placedAt;
            if ($placedAt !== '') {
                $ts = strtotime($placedAt);
                if ($ts !== false) {
                    $row['placementYear'] = (int) date('Y', $ts);
                }
            }

            $rows[] = $row;
        }

        usort($rows, static function (array $a, array $b): int {
            $an = (string) ($a['displayName'] ?? $a['user']['name'] ?? '');
            $bn = (string) ($b['displayName'] ?? $b['user']['name'] ?? '');

            return strcasecmp($an, $bn);
        });

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * Students with selfPlacement.status = pending (awaiting approve/reject).
     * Admin: campus-wide. Officer/HOD: department-scoped. Same list shape for all.
     *
     * @param array<string, mixed> $ctx
     * @return list<array<string, mixed>>
     */
    public function listPendingSelfPlacements(array $ctx, ?string $query = null): array
    {
        $studentModel = new StudentModel();
        $deptModel = new DepartmentModel();
        $userModel = new UserModel();

        $departments = [];
        foreach ($deptModel->findAll([], 200) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $filter['selfPlacement.status'] = 'pending';

        $students = $studentModel->findAll($filter, 5000);
        $userIds = [];
        foreach ($students as $s) {
            $uid = trim((string) ($s['userId'] ?? ''));
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
        }
        $usersById = $userModel->findByIds(array_keys($userIds));

        $rows = [];
        foreach ($students as $s) {
            if (!empty($ctx['staffScope']) && !StaffContext::studentMatchesScope($s, $ctx)) {
                continue;
            }
            // Already marked placed should not stay in the review queue.
            if (($s['placed'] ?? false) === true) {
                continue;
            }
            $self = is_array($s['selfPlacement'] ?? null) ? $s['selfPlacement'] : null;
            if ($self === null || (string) ($self['status'] ?? '') !== 'pending') {
                continue;
            }

            $userId = (string) ($s['userId'] ?? '');
            $deptId = (string) ($s['departmentId'] ?? '');
            $u = $userId !== '' ? ($usersById[$userId] ?? null) : null;
            $dept = $departments[$deptId] ?? null;

            $row = DocumentHelper::serialize($s) ?? [];
            $row = $this->enrichStudentListRow($row, $s, $u, false);
            $row['id'] = (string) ($row['id'] ?? $row['_id'] ?? '');
            $row['studentId'] = $row['id'];
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : ($row['department'] ?? null);
            $row['selfPlacement'] = DocumentHelper::serialize($self) ?? $self;
            $row['placementStatus'] = 'pending_placement';
            $row['placementCompany'] = (string) ($self['companyName'] ?? '');
            $row['placementRole'] = (string) ($self['role'] ?? '');
            $rows[] = $row;
        }

        usort($rows, static function (array $a, array $b): int {
            $an = (string) ($a['displayName'] ?? $a['user']['name'] ?? '');
            $bn = (string) ($b['displayName'] ?? $b['user']['name'] ?? '');

            return strcasecmp($an, $bn);
        });

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * True when $placedAt parses to a real date in the given calendar year.
     */
    private function isPlacementInYear(string $placedAt, int $year): bool
    {
        $placedAt = trim($placedAt);
        if ($placedAt === '') {
            return false;
        }
        $ts = strtotime($placedAt);
        if ($ts === false) {
            return false;
        }

        return (int) date('Y', $ts) === $year;
    }

    /**
     * Complete AES roster for one selected placement class, without requiring
     * an existing local student/profile record.
     *
     * When $matchCohort is true, include all semester variants of the same class
     * (e.g. MCAINT2022-27-S8 with MCAINT2022-27-S9) and skip the final-year-only
     * gate so the full CT/CoCT roster is returned.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listAesClassStudents(
        array $ctx,
        string $programme,
        string $batch,
        bool $matchCohort = false
    ): array {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        $batch = trim($batch);
        if ($programme === '' || $batch === '') {
            return [];
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $records = $this->resolveAesRecordsForClassList(
            $ctx,
            $programme,
            $batch,
            $matchCohort,
            $campusWide,
            $deptAesId
        );
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $localByKey = $this->indexLocalStudentsForClassRoster($ctx);
        $wantCohort = ClassInchargeRegistry::cohortKey($batch);
        $rows = [];
        $seen = [];

        foreach ($records as $record) {
            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }
            if (!$this->isAesStudyingStudent($record)) {
                continue;
            }

            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
                $normKey = $this->normalizeStudentAdmnoKey($key);
                if ($normKey !== '' && isset($localByKey[$normKey])) {
                    $local = $localByKey[$normKey];
                    break;
                }
            }
            // Index already covers the department — skip per-row AES/DB lookups (slow).

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            $rowBatch = trim((string) ($row['classBatch'] ?? $record['stud_class'] ?? $record['classBatch'] ?? ''));
            if (!$this->classBatchMatchesSelection($rowBatch, $batch, $matchCohort, $wantCohort)) {
                continue;
            }
            // Placement class lists are cohort-scoped. Programme codes on AES can be
            // blank/mislabelled for late-fee classmates — do not drop them here.
            if (!$matchCohort) {
                $rowProgramme = DepartmentProgrammeCatalog::resolveProgrammeCode((string) (
                    $row['stud_course']
                    ?? $row['programme']
                    ?? ''
                ));
                $classProgramme = $this->placementProgrammeCode(trim(implode(' ', array_filter([
                    (string) ($row['classBatch'] ?? ''),
                    (string) ($row['stud_class'] ?? ''),
                    (string) ($row['stud_course'] ?? ''),
                    (string) ($row['programme'] ?? ''),
                ]))));
                $effectiveProgramme = $classProgramme !== '' ? $classProgramme : $rowProgramme;
                $wantProgramme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
                if ($wantProgramme === '' || (
                    strcasecmp($effectiveProgramme, $wantProgramme) !== 0
                    && strcasecmp($rowProgramme, $wantProgramme) !== 0
                )) {
                    continue;
                }
            }

            $key = $this->normalizeStudentAdmnoKey((string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        // Cohort matching keeps S8/S9 peers already in the directory, but AES
        // getAllStudInfo4Placement often omits late-fee classmates still on an
        // earlier semester. Fill small admno gaps with individual lookups
        // (capped) so class strength stays complete (e.g. INMCA 57 = 55 + 2).
        return $this->supplementAesClassRosterGaps(
            $rows,
            $seen,
            $programme,
            $batch,
            $dept,
            $deptCode,
            $deptName,
            $localByKey,
            $matchCohort
        );
    }

    /**
     * Alumni directory rows for a staff/officer department scope (AES stud_role).
     *
     * @param array<string, mixed> $ctx
     * @return list<array<string, mixed>>
     */
    public function listAlumniDirectoryRecordsForScope(array $ctx): array
    {
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);

        return $this->fetchAesAlumniDirectoryRecords($deptAesId, $campusWide, $ctx);
    }

    /**
     * Class-scoped AES roster via getStudInfo4Placement (batch label variants included).
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed>|null $dept
     * @param array<string, array<string, mixed>> $localByKey
     * @param 'studying'|'alumni'|'any' $roleMode
     * @return list<array<string, mixed>>
     */
    private function listAesClassPlacementRoster(
        array $ctx,
        string $programme,
        string $batch,
        ?array $dept,
        string $deptCode,
        string $deptName,
        string $deptAesId,
        array $localByKey,
        bool $matchCohort,
        string $roleMode = 'studying'
    ): array {
        $deptAesId = trim($deptAesId);
        $batch = trim($batch);
        if ($deptAesId === '' || $batch === '') {
            return [];
        }

        $records = (new AesApiService())->fetchClassStudInfo4Placement(
            $deptAesId,
            $programme,
            $batch,
            !empty($ctx['placementForceLiveAes'])
        );
        if ($records === []) {
            return [];
        }

        $wantCohort = ClassInchargeRegistry::cohortKey($batch);
        $rows = [];
        $seen = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }

            if ($roleMode === 'studying') {
                if (!$this->isAesStudyingStudent($record)) {
                    continue;
                }
            } elseif ($roleMode === 'alumni') {
                $alumniRow = $this->recordQualifiesForAlumniTab($record)
                    || $this->isAesAlumniDirectoryRecord($record);
                if (!$alumniRow && $this->isAesStudyingStudent($record)) {
                    continue;
                }
            }

            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
                $normKey = $this->normalizeStudentAdmnoKey($key);
                if ($normKey !== '' && isset($localByKey[$normKey])) {
                    $local = $localByKey[$normKey];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            $rowBatch = trim((string) ($row['classBatch'] ?? $record['stud_class'] ?? $record['classBatch'] ?? ''));
            if (!$this->classBatchMatchesSelection($rowBatch, $batch, $matchCohort, $wantCohort)) {
                continue;
            }

            $key = $this->normalizeStudentAdmnoKey((string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        return $this->supplementAesClassRosterGaps(
            $rows,
            $seen,
            $programme,
            $batch,
            $dept,
            $deptCode,
            $deptName,
            $localByKey,
            $matchCohort
        );
    }

    /**
     * Last-resort sync roster when role-specific filters drop every class API row.
     *
     * @param array<string, mixed> $ctx
     * @return list<array<string, mixed>>
     */
    public function listAesClassStudentsFromClassApi(
        array $ctx,
        string $programme,
        string $batch,
        bool $matchCohort = false,
        string $roleMode = 'any'
    ): array {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        $batch = trim($batch);
        if ($programme === '' || $batch === '') {
            return [];
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        if ($campusWide) {
            return [];
        }

        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $deptAesId = (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        if ($deptAesId === '') {
            return [];
        }

        $localByKey = $this->indexLocalStudentsForClassRoster($ctx);
        $mode = in_array($roleMode, ['studying', 'alumni', 'any'], true) ? $roleMode : 'any';

        return $this->listAesClassPlacementRoster(
            $ctx,
            $programme,
            $batch,
            $dept,
            $deptCode,
            $deptName,
            $deptAesId,
            $localByKey,
            $matchCohort,
            $mode
        );
    }

    /**
     * Alumni class roster for Placements &amp; Higher Ed (passed-out AES rows).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listAesAlumniClassStudents(
        array $ctx,
        string $programme,
        string $batch,
        bool $matchCohort = false
    ): array {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        $batch = trim($batch);
        if ($programme === '' || $batch === '') {
            return [];
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $localByKey = $this->indexLocalStudentsForClassRoster($ctx);
        $wantCohort = ClassInchargeRegistry::cohortKey($batch);
        $rows = [];
        $seen = [];

        if (!$campusWide && $deptAesId !== '' && $batch !== '') {
            $fromClass = $this->listAesClassPlacementRoster(
                $ctx,
                $programme,
                $batch,
                $dept,
                $deptCode,
                $deptName,
                $deptAesId,
                $localByKey,
                true,
                'alumni'
            );
            if ($fromClass !== []) {
                return $fromClass;
            }
        }

        foreach ($this->listAlumniDirectoryRecordsForScope($ctx) as $record) {
            if (!$this->recordQualifiesForAlumniTab($record)) {
                continue;
            }
            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }

            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            if ($admno === '') {
                continue;
            }

            $local = null;
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            $rowBatch = trim((string) ($row['classBatch'] ?? $record['stud_class'] ?? ''));
            if (!$this->classBatchMatchesSelection($rowBatch, $batch, $matchCohort, $wantCohort)) {
                continue;
            }
            if (!$matchCohort) {
                $rowProgramme = DepartmentProgrammeCatalog::resolveProgrammeCode((string) (
                    $row['stud_course'] ?? $row['programme'] ?? ''
                ));
                $wantProgramme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
                if ($wantProgramme !== '' && $rowProgramme !== '' && strcasecmp($rowProgramme, $wantProgramme) !== 0) {
                    continue;
                }
            }

            $key = $this->normalizeStudentAdmnoKey((string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        return $rows;
    }

    /**
     * Complete AES roster for one programme / branch (MCA, INMCA, CS, …),
     * without requiring a class/batch selection. Includes every studying
     * student in that programme, not only final-year rows.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listAesProgrammeStudents(array $ctx, string $programme): array
    {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        if ($programme === '') {
            return [];
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $staffBatches = !empty($ctx['staffScope']) && empty($ctx['placementRegistryWide'])
            ? StaffContext::assignedClassBatches($ctx)
            : [];

        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $records = $this->fetchAesDirectoryRecordsForProgramme($deptAesId, $programme, $campusWide, $ctx);
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $localByKey = $this->indexLocalStudentsForClassRoster($ctx);
        $rows = [];
        $seen = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }
            if (!$this->isAesStudyingStudent($record)) {
                continue;
            }
            if (!$this->aesDirectoryRecordMatchesProgramme($record, $programme)) {
                continue;
            }

            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
                $normKey = $this->normalizeStudentAdmnoKey($key);
                if ($normKey !== '' && isset($localByKey[$normKey])) {
                    $local = $localByKey[$normKey];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            if ($staffBatches !== [] && !StaffContext::classBatchMatchesAssigned(
                StaffContext::studentClassBatch($row),
                $staffBatches
            )) {
                continue;
            }

            $key = $this->normalizeStudentAdmnoKey((string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * AES alumni roster for one programme (stud_role = Alumni), for Placements &amp; Higher Ed.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listAlumniProgrammeStudents(array $ctx, string $programme): array
    {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        if ($programme === '') {
            return [];
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $localByKey = $this->indexLocalStudentsForClassRoster($ctx);
        $rows = [];
        $seen = [];

        foreach ($this->fetchAesAlumniDirectoryRecords($deptAesId, $campusWide, $ctx) as $record) {
            if (!$this->recordQualifiesForAlumniTab($record)) {
                continue;
            }
            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }
            if (!$this->aesDirectoryRecordMatchesProgramme($record, $programme)) {
                continue;
            }

            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            if ($admno === '') {
                continue;
            }

            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            if (!$this->isPlacementStudentListCandidate(
                is_array($local) ? $local : ['registerNumber' => $admno],
                null,
                $row,
                false
            )) {
                continue;
            }

            $key = $this->normalizeStudentAdmnoKey((string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        return $rows;
    }

    /**
     * PlaceHub students in the selected programme / branch.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listLocalProgrammeStudents(array $ctx, string $programme): array
    {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        if ($programme === '') {
            return [];
        }

        $deptWideLocal = empty($ctx['staffScope']) || !empty($ctx['placementRegistryWide']);
        $source = $deptWideLocal
            ? (new StudentModel())->findAll(PlacementOfficerContext::studentCollectionFilter($ctx), 5000)
            : $this->listLocalStaffClassRosterRows($ctx);

        $rows = [];
        foreach ($source as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hint = trim(implode(' ', array_filter([
                (string) ($row['classBatch'] ?? ''),
                (string) ($row['stud_class'] ?? ''),
                (string) ($row['stud_course'] ?? ''),
                (string) ($row['programme'] ?? ''),
                (string) ($row['course'] ?? ''),
                (string) ($row['branch'] ?? ''),
                StaffContext::studentClassBatch($row),
            ])));
            $detected = $this->placementProgrammeCode($hint);
            if ($detected === '') {
                $detected = DepartmentProgrammeCatalog::resolveProgrammeCode($hint);
            }
            if ($detected === '' || strcasecmp($detected, $programme) !== 0) {
                continue;
            }
            if ($programme === 'MCA' && $this->placementProgrammeCode($hint) === 'INMCA') {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * AES directory for a programme: one dept (or campus) fetch, then PHP filter.
     *
     * AES getAllStudInfo4Placement does not reliably filter by stud_course — calling
     * INMCA then MCAINT (etc.) re-downloads the same large payload. Reuse the shared
     * dept cache from fetchAesDirectoryRecords() instead.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAesDirectoryRecordsForProgramme(
        string $deptAesId,
        string $programme,
        bool $campusWide,
        array $ctx = []
    ): array {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        $records = $this->fetchAesDirectoryRecords($deptAesId, $campusWide, $ctx);
        if ($programme === '' || $records === []) {
            return $records;
        }

        $cacheKey = ($campusWide ? 'campus' : ('dept:' . $deptAesId)) . ':prog:' . $programme;
        if (isset(self::$aesDirectoryCache[$cacheKey])) {
            return self::$aesDirectoryCache[$cacheKey];
        }

        $filtered = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            if ($this->aesDirectoryRecordMatchesProgramme($record, $programme)) {
                $filtered[] = $record;
            }
        }

        // Odd AES labels: keep full dept roster so cohort/batch matching can still work.
        return self::$aesDirectoryCache[$cacheKey] = ($filtered !== [] ? $filtered : $records);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function aesDirectoryRecordMatchesProgramme(array $record, string $programme): bool
    {
        $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        if ($programme === '') {
            return true;
        }

        $hint = trim(implode(' ', array_filter([
            (string) ($record['stud_course'] ?? ''),
            (string) ($record['stud_cource_short'] ?? ''),
            (string) ($record['stud_class'] ?? ''),
            (string) ($record['stud_branch'] ?? ''),
            (string) ($record['programme'] ?? ''),
        ])));
        $detected = $this->placementProgrammeCode($hint);
        if ($detected !== '' && strcasecmp($detected, $programme) === 0) {
            return true;
        }

        $resolved = DepartmentProgrammeCatalog::resolveProgrammeCode((string) (
            $record['stud_course'] ?? $record['stud_cource_short'] ?? ''
        ));
        if ($resolved !== '' && strcasecmp($resolved, $programme) === 0) {
            // Regular MCA course label must not pull Integrated MCA classmates.
            if ($programme === 'MCA' && $this->placementProgrammeCode($hint) === 'INMCA') {
                return false;
            }
            return true;
        }

        $branch = strtoupper(trim((string) ($record['stud_branch'] ?? '')));
        if ($programme === 'INMCA' && $branch === 'INTEGRATED') {
            return true;
        }

        return false;
    }

    /**
     * PlaceHub students in the same class cohort as $batch (any semester suffix).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listLocalClassStudentsForBatch(array $ctx, string $batch): array
    {
        $batch = trim($batch);
        if ($batch === '') {
            return [];
        }
        $wantCohort = ClassInchargeRegistry::cohortKey($batch);
        $rows = [];
        foreach ($this->listLocalDepartmentRosterRows($ctx) as $row) {
            $rowBatch = StaffContext::studentClassBatch($row);
            if ($this->classBatchMatchesSelection($rowBatch, $batch, true, $wantCohort)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * All PlaceHub students in the staff/placement-officer department (not CT-assigned only).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listLocalDepartmentRosterRows(array $ctx): array
    {
        $studentModel = new StudentModel();
        $userModel = new UserModel();
        $deptModel = new DepartmentModel();

        $departments = [];
        foreach ($deptModel->findAll([], 400) as $d) {
            $departments[(string) ($d['_id'] ?? '')] = $d;
        }

        $rows = [];
        foreach ($studentModel->findAll(PlacementOfficerContext::studentCollectionFilter($ctx), 10000) as $student) {
            $userId = (string) ($student['userId'] ?? '');
            $user = $userId !== '' ? $userModel->findById($userId) : null;
            if (is_array($user)) {
                $role = (string) ($user['role'] ?? '');
                if ($role !== '' && $role !== 'student') {
                    continue;
                }
                if (($user['status'] ?? '') === 'blocked') {
                    continue;
                }
            }

            $deptId = (string) ($student['departmentId'] ?? '');
            $dept = $departments[$deptId] ?? null;
            $row = DocumentHelper::serialize($student) ?? [];
            $row = $this->enrichStudentListRow($row, $student, $user, false);
            $admno = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? $student['registerNumber'] ?? '')));
            if ($admno !== '') {
                $row['admno'] = $admno;
                $row['registerNumber'] = $admno;
            }
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : ($row['department'] ?? null);
            if (!$this->isPlacementStudentListCandidate($student, $user, $row, false)) {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Exact batch, normalized code, or same cohort (MCAINT2022-27-S8 ↔ S9).
     */
    private function classBatchMatchesSelection(
        string $rowBatch,
        string $wantBatch,
        bool $matchCohort,
        string $wantCohort = ''
    ): bool {
        $rowBatch = trim($rowBatch);
        $wantBatch = trim($wantBatch);
        if ($rowBatch === '' || $wantBatch === '') {
            return false;
        }
        if (strcasecmp($rowBatch, $wantBatch) === 0) {
            return true;
        }
        if (strcasecmp(
            DepartmentProgrammeCatalog::normalizeCode($rowBatch),
            DepartmentProgrammeCatalog::normalizeCode($wantBatch)
        ) === 0) {
            return true;
        }
        if (!$matchCohort) {
            return false;
        }
        if ($wantCohort === '') {
            $wantCohort = ClassInchargeRegistry::cohortKey($wantBatch);
        }

        if ($wantCohort !== ''
            && strcasecmp(ClassInchargeRegistry::cohortKey($rowBatch), $wantCohort) === 0) {
            return true;
        }

        return ClassInchargeRegistry::batchesSameAdmissionCohort($rowBatch, $wantBatch);
    }

    /**
     * AES getAllStudInfo4Placement often omits a few classmates still marked on an
     * earlier semester (e.g. INMCA strength 57 = 55×S9 + 2×S8). Fill admno gaps
     * with individual getStudInfo4Placement lookups for the same cohort.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, true> $seen
     * @param array<string, mixed>|null $dept
     * @param array<string, array<string, mixed>> $localByKey
     * @return array<int, array<string, mixed>>
     */
    private function supplementAesClassRosterGaps(
        array $rows,
        array &$seen,
        string $programme,
        string $batch,
        ?array $dept,
        string $deptCode,
        string $deptName,
        array $localByKey = [],
        bool $fillFullRange = false
    ): array {
        $cohort = $this->cohortPrefixFromBatch($batch);
        if ($cohort === '' || $rows === []) {
            return $rows;
        }

        $admnos = [];
        foreach ($rows as $row) {
            $admno = (int) preg_replace('/\D+/', '', (string) ($row['admno'] ?? $row['registerNumber'] ?? ''));
            if ($admno > 0) {
                $admnos[$admno] = true;
            }
        }
        if (count($admnos) < 2) {
            return $rows;
        }

        $sorted = array_keys($admnos);
        sort($sorted, SORT_NUMERIC);
        $gapAdmnos = [];
        for ($i = 0, $n = count($sorted); $i < $n - 1; $i++) {
            $a = $sorted[$i];
            $b = $sorted[$i + 1];
            $gap = $b - $a;
            // Skip large jumps (lateral/odd admnos like 14170 → 14998).
            if ($gap <= 1 || $gap > 5) {
                continue;
            }
            for ($candidate = $a + 1; $candidate < $b; $candidate++) {
                $gapAdmnos[] = (string) $candidate;
            }
        }
        // Hard cap: never do more than a handful of individual AES lookups.
        if (count($gapAdmnos) > 6) {
            $gapAdmnos = array_slice($gapAdmnos, 0, 6);
        }
        if ($gapAdmnos === []) {
            return $rows;
        }

        $wantProgramme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        $api = new AesApiService();
        foreach ($gapAdmnos as $admno) {
            $key = $this->normalizeStudentAdmnoKey($admno);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            try {
                // Full profile — fetchStudInfoPlacementRow() only returns course/branch/class.
                $record = $api->fetchStudentPlacementProfile(['admno' => $admno]);
            } catch (\Throwable) {
                continue;
            }
            if ($record === [] || !$this->isAesStudyingStudent($record)) {
                continue;
            }

            $class = trim((string) ($record['stud_class'] ?? $record['classBatch'] ?? ''));
            $classNorm = DepartmentProgrammeCatalog::normalizeCode($class);
            $cohortNorm = DepartmentProgrammeCatalog::normalizeCode($cohort);
            if ($cohortNorm === '' || !str_starts_with($classNorm, $cohortNorm)) {
                continue;
            }

            $hint = trim(implode(' ', array_filter([
                (string) ($record['stud_course'] ?? ''),
                (string) ($record['stud_cource_short'] ?? ''),
                (string) ($record['stud_branch'] ?? ''),
                $class,
            ])));
            $detected = $this->placementProgrammeCode($hint);
            $resolvedCourse = DepartmentProgrammeCatalog::resolveProgrammeCode((string) (
                $record['stud_course'] ?? $record['stud_cource_short'] ?? ''
            ));
            // Cohort membership already validated; programme check is best-effort only.
            if (!$fillFullRange && $wantProgramme !== ''
                && strcasecmp($detected, $wantProgramme) !== 0
                && strcasecmp($resolvedCourse, $wantProgramme) !== 0
                && !($wantProgramme === 'INMCA' && strcasecmp((string) ($record['stud_branch'] ?? ''), 'Integrated') === 0)
            ) {
                continue;
            }

            // Attach to the selected class so department filters keep the classmate.
            $record['stud_class'] = $batch;
            $record['classBatch'] = $batch;
            if (trim((string) ($record['admno'] ?? $record['stud_admno'] ?? '')) === '') {
                $record['admno'] = $admno;
                $record['stud_admno'] = $admno;
            }

            $local = $localByKey[$key] ?? $localByKey[strtoupper($admno)] ?? null;
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            if ($local === null && $regNo !== '' && isset($localByKey[$regNo])) {
                $local = $localByKey[$regNo];
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            $row['classBatch'] = $batch;
            $row['stud_class'] = $batch;
            $seen[$key] = true;
            $rows[] = $row;
        }

        return $rows;
    }

    /** Normalize admission keys so 014570 and 14570 collapse. */
    private function normalizeStudentAdmnoKey(string $value): string
    {
        $value = strtoupper(trim($value));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d+$/', $value) === 1) {
            return ltrim($value, '0') ?: '0';
        }

        return $value;
    }

    /**
     * Full class roster for staff CT/CoCT assignments — uses listAesClassStudents
     * (with admno-gap supplementation) so classmates still on an earlier semester
     * appear alongside the current batch (e.g. INMCA 57 = 55×S9 + 2×S8).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    private function listStaffClassRosterRows(array $ctx): array
    {
        $staffBatches = StaffContext::assignedClassBatches($ctx);
        if ($staffBatches === []) {
            return [];
        }

        $byAdmno = [];
        foreach ($staffBatches as $cohort) {
            $cohort = trim((string) $cohort);
            if ($cohort === '') {
                continue;
            }

            $programme = $this->placementProgrammeCode($cohort);
            if ($programme === '') {
                $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($cohort);
            }
            if ($programme === '') {
                continue;
            }

            $semesterBatch = $this->resolvePrimaryClassBatchForCohort($ctx, $cohort);
            if ($semesterBatch === '') {
                $semesterBatch = $cohort;
            }

            foreach ($this->listAesClassStudents($ctx, $programme, $semesterBatch, true) as $row) {
                $key = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
                if ($key === '') {
                    continue;
                }
                $byAdmno[$key] = $row;
            }
        }

        return array_values($byAdmno);
    }

    /**
     * Local PlaceHub rows for the staff member's assigned cohorts, without the
     * final-year-only restriction. This keeps the Students page aligned with the
     * real class roster even when a few classmates still carry an older semester
     * label like S8 inside the same 2022-27 cohort.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    private function listLocalStaffClassRosterRows(array $ctx): array
    {
        $staffBatches = StaffContext::assignedClassBatches($ctx);
        if ($staffBatches === []) {
            return [];
        }

        $studentModel = new StudentModel();
        $userModel = new UserModel();
        $deptModel = new DepartmentModel();

        $departments = [];
        foreach ($deptModel->findAll([], 400) as $d) {
            $departments[(string) ($d['_id'] ?? '')] = $d;
        }

        $rows = [];
        foreach ($studentModel->findAll(PlacementOfficerContext::studentCollectionFilter($ctx), 10000) as $student) {
            if (!StaffContext::classBatchMatchesAssigned(
                StaffContext::studentClassBatch($student),
                $staffBatches
            )) {
                continue;
            }

            $userId = (string) ($student['userId'] ?? '');
            $user = $userId !== '' ? $userModel->findById($userId) : null;
            if (is_array($user)) {
                $role = (string) ($user['role'] ?? '');
                if ($role !== '' && $role !== 'student') {
                    continue;
                }
                if (($user['status'] ?? '') === 'blocked') {
                    continue;
                }
            }

            $deptId = (string) ($student['departmentId'] ?? '');
            $dept = $departments[$deptId] ?? null;
            $row = DocumentHelper::serialize($student) ?? [];
            $row = $this->enrichStudentListRow($row, $student, $user, false);
            $admno = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? $student['registerNumber'] ?? '')));
            if ($admno !== '') {
                $row['admno'] = $admno;
                $row['registerNumber'] = $admno;
            }
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : ($row['department'] ?? null);
            if (!$this->isPlacementStudentListCandidate($student, $user, $row, false)) {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Pick the dominant semester batch for a cohort (highest S, tie-break by headcount).
     *
     * @param array<string, mixed> $ctx
     */
    private function resolvePrimaryClassBatchForCohort(array $ctx, string $cohort): string
    {
        $cohort = strtoupper(trim($cohort));
        if ($cohort === '') {
            return '';
        }
        if (preg_match('/-S\d+$/i', $cohort) === 1) {
            return $cohort;
        }

        $cohortNorm = DepartmentProgrammeCatalog::normalizeCode($cohort);
        if ($cohortNorm === '') {
            return '';
        }

        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $records = $this->fetchAesDirectoryRecords($deptAesId, $campusWide, $ctx);

        $batchCounts = [];
        foreach ($records as $record) {
            if (!$this->isAesStudyingStudent($record)) {
                continue;
            }
            $class = trim((string) ($record['stud_class'] ?? $record['classBatch'] ?? ''));
            if ($class === '') {
                continue;
            }
            $classNorm = DepartmentProgrammeCatalog::normalizeCode($class);
            if (!str_starts_with($classNorm, $cohortNorm)) {
                continue;
            }
            $batchCounts[$class] = ($batchCounts[$class] ?? 0) + 1;
        }

        if ($batchCounts === []) {
            return '';
        }

        uksort(
            $batchCounts,
            static function (string $a, string $b) use ($batchCounts): int {
                $countCmp = ($batchCounts[$b] ?? 0) <=> ($batchCounts[$a] ?? 0);
                if ($countCmp !== 0) {
                    return $countCmp;
                }

                return self::semesterFromBatchLabel($b) <=> self::semesterFromBatchLabel($a);
            }
        );

        return (string) array_key_first($batchCounts);
    }

    private static function semesterFromBatchLabel(string $batch): int
    {
        if (preg_match('/-S(\d+)$/i', $batch, $m) === 1) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * Cohort prefix shared by semester variants, e.g. MCAINT2022-27-S9 → MCAINT2022-27.
     */
    private function cohortPrefixFromBatch(string $batch): string
    {
        $batch = strtoupper(trim($batch));
        if ($batch === '') {
            return '';
        }
        if (preg_match(
            '/^((?:MCAINT|INMCA|MCA|BCA|[A-Z]{2,10})\d{4}\s*[-–]\s*\d{2,4})/',
            $batch,
            $m
        ) === 1) {
            return strtoupper(preg_replace('/\s+/', '', $m[1]) ?? $m[1]);
        }

        return '';
    }

    /**
     * Campus studying students for admin Students → Registered / Non-Registered.
     * Reads student_details. Does not call AES.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCampusFinalYearStudents(?string $query = null): array
    {
        return $this->listCampusDirectoryFromTable('student', $query);
    }

    /**
     * Students page rows stored by Sync from AES.
     *
     * @param 'student'|'alumni' $kind
     * @return list<array<string, mixed>>
     */
    private function listCampusDirectoryFromTable(string $kind, ?string $query = null): array
    {
        $rows = (new \PMS\Models\StudentDirectoryTable())->listByRole($kind);
        if ($kind === 'student' && $rows !== []) {
            $registered = $this->registeredAdmissionNumbers();
            foreach ($rows as &$row) {
                $key = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
                $local = $key !== '' ? ($registered[$key] ?? null) : null;
                $isRegistered = is_array($local) && !empty($local['registered']);
                $row['registrationStatus'] = $isRegistered ? 'registered' : 'non_registered';
                $row['policyAccepted'] = $isRegistered;
                if (is_array($local) && ($local['studentId'] ?? '') !== '') {
                    $sid = (string) $local['studentId'];
                    $row['studentId'] = $sid;
                    if (Security::isValidId($sid)) {
                        $row['_id'] = $sid;
                    }
                }
            }
            unset($row);
        }

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * Local placement-policy registration, keyed by admission number.
     * Does not read or write student_details.
     *
     * @return array<string, array{registered:bool,studentId:string}>
     */
    private function registeredAdmissionNumbers(): array
    {
        $index = [];
        try {
            $stmt = \PMS\Config\Database::pdo()->query(
                'SELECT id,
                    JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.registerNumber\')) AS register_number,
                    JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.admno\')) AS admno,
                    JSON_EXTRACT(payload, \'$.policyAccepted\') AS policy_accepted,
                    JSON_EXTRACT(payload, \'$.placementPolicyAccepted\') AS placement_accepted,
                    JSON_EXTRACT(payload, \'$.internshipPolicyAccepted\') AS internship_accepted,
                    JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.placementPolicyVersion\')) AS placement_version,
                    JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.internshipPolicyVersion\')) AS internship_version
                 FROM `students`'
            );
        } catch (\Throwable) {
            return [];
        }

        $policy = new PlacementPolicySettingsModel();
        while ($row = $stmt->fetch()) {
            if (!is_array($row)) {
                continue;
            }
            $profile = [
                'policyAccepted'            => $this->jsonFlag($row['policy_accepted'] ?? null),
                'placementPolicyAccepted'   => $this->jsonFlag($row['placement_accepted'] ?? null),
                'internshipPolicyAccepted'  => $this->jsonFlag($row['internship_accepted'] ?? null),
                'placementPolicyVersion'    => (string) ($row['placement_version'] ?? ''),
                'internshipPolicyVersion'   => (string) ($row['internship_version'] ?? ''),
            ];
            $state = $policy->registrationState($profile);
            $entry = [
                'registered' => !empty($state['policyAccepted']),
                'studentId'  => (string) ($row['id'] ?? ''),
            ];
            foreach (['register_number', 'admno'] as $field) {
                $key = strtoupper(trim((string) ($row[$field] ?? '')));
                if ($key === '' || strcasecmp($key, 'null') === 0) {
                    continue;
                }
                $index[$key] = $entry;
            }
        }

        return $index;
    }

    private function jsonFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim((string) $value));

        return $text === '1' || $text === 'true';
    }

    /**
     * Admin Students tabs: synced campus snapshot only.
     *
     * @param 'student'|'alumni' $kind
     * @return array<int, array<string, mixed>>
     */
    private function listCampusDirectoryFromSnapshot(string $kind, ?string $query = null): array
    {
        @set_time_limit(0);
        $this->boostMemoryForAesDirectoryLoad();
        $payload = $this->readCampusDirectorySnapshotPayload();
        $records = $kind === 'alumni'
            ? $this->alumniRecordsExcludingStudyingStudents($payload)
            : $this->studyingRecordsFromCampusDirectoryPayload($payload);
        if ($records === []) {
            return [];
        }

        if ($kind === 'alumni') {
            return $this->filterStudentRows($this->slimCampusAlumniList($records), $query);
        }

        $ctx = [
            'isAdmin'      => true,
            'campusWide'   => true,
            'departmentId' => null,
            'department'   => null,
            'profile'      => null,
        ];
        $localByKey = $this->indexLocalStudentsForAesMerge($ctx);
        $registration = $kind === 'student'
            ? (new \PMS\Models\StudentDetailsModel())->registrationStatusIndex('student')
            : [];
        $rows = [];
        $seen = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            if ($kind === 'student' && !$this->isAesStudyingStudent($record)) {
                continue;
            }

            $admno = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($admno === '' && $kind === 'alumni') {
                $admno = $this->alumniFallbackIdentity($record);
                if ($admno !== '') {
                    $record['noAdmno'] = true;
                }
            }
            if ($admno === '' || isset($seen[$admno])) {
                continue;
            }
            $record['admno'] = $admno;
            if ($kind === 'student') {
                $status = strtolower(trim((string) ($record['registrationStatus'] ?? '')));
                if ($status !== 'registered' && $status !== 'non_registered') {
                    $record['registrationStatus'] = $registration[$admno] ?? 'non_registered';
                }
                $record['stud_role'] = 'Student';
                $record['studRole'] = 'student';
            } else {
                $record['stud_role'] = 'Alumni';
                $record['studRole'] = 'alumni';
            }

            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, null, '', '');
            if ($row === null) {
                continue;
            }
            if ($kind === 'student' && !$this->isPlacementStudentListCandidate(
                is_array($local) ? $local : ['registerNumber' => $admno],
                null,
                $row,
                false
            )) {
                continue;
            }
            if ($kind === 'alumni') {
                $row['studRole'] = 'alumni';
                $row['stud_role'] = 'Alumni';
                unset($row['registrationStatus'], $row['policyAccepted']);
            }
            $seen[$admno] = true;
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * Alumni table rows from the saved directory. No per-person AES or database lookup.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function slimCampusAlumniList(array $records): array
    {
        $rows = [];
        $seen = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $admno = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            $noAdmno = !empty($record['noAdmno']);
            if ($admno === '') {
                $admno = $this->alumniFallbackIdentity($record);
                $noAdmno = $admno !== '';
            }
            if ($admno === '' || isset($seen[$admno])) {
                continue;
            }
            $seen[$admno] = true;
            $name = trim((string) (
                $record['stud_name']
                ?? $record['name']
                ?? $record['displayName']
                ?? $record['studentName']
                ?? ''
            ));
            $batch = trim((string) ($record['classBatch'] ?? $record['stud_class'] ?? ''));
            $dept = trim((string) (
                $record['departmentName']
                ?? $record['parentDepartmentName']
                ?? $record['stud_branch']
                ?? $record['stud_course']
                ?? $record['stud_cource_short']
                ?? $record['programme']
                ?? ''
            ));
            if (in_array(strtolower($dept), ['student', 'stud', 'alumni', 'alumnus'], true)) {
                $dept = '';
            }
            if (in_array(strtolower($batch), ['student', 'stud', 'alumni', 'alumnus'], true)) {
                $batch = '';
            }
            $rows[] = [
                'id'             => $admno,
                'registerNumber' => $noAdmno ? '' : $admno,
                'admno'          => $noAdmno ? '' : $admno,
                'noAdmno'        => $noAdmno,
                'displayName'    => $name !== '' ? $name : '—',
                'name'           => $name,
                'departmentName' => $dept,
                'classBatch'     => $batch,
                'studRole'       => 'alumni',
                'stud_role'      => 'Alumni',
            ];
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? ''),
                (string) ($b['displayName'] ?? '')
            )
        );

        return $rows;
    }

    /**
     * Last manual AES sync metadata for admin Students page (campus studying + alumni directories).
     *
     * @return array<string, mixed>
     */
    public function getCampusStudyingDirectorySyncMeta(): array
    {
        $directory = new \PMS\Models\StudentDirectoryTable();
        if ($directory->isReady()) {
            $counts = $directory->counts();

            return [
                'syncedAt'             => $this->syncTimestampIsoUtc($counts['syncedAt']),
                'studentRecordCount'   => $counts['student'],
                'alumniRecordCount'    => $counts['alumni'],
                'fetchedStudents'      => $counts['student'],
                'fetchedAlumni'        => $counts['alumni'],
                'studentAlumniOverlap' => 0,
                'recordCount'          => $counts['student'] + $counts['alumni'],
                'hasStudentSnapshot'   => $counts['student'] > 0,
                'hasAlumniSnapshot'    => $counts['alumni'] > 0,
                'hasSnapshot'          => ($counts['student'] + $counts['alumni']) > 0,
                'source'               => 'student_details',
            ];
        }

        $detailsModel = new \PMS\Models\StudentDetailsModel();
        $payload = $this->readCampusDirectorySnapshotPayload();
        $fetchedStudents = (int) ($payload['fetchedStudents'] ?? $payload['studentRecordCount'] ?? 0);
        $fetchedAlumni = (int) ($payload['fetchedAlumni'] ?? $payload['alumniRecordCount'] ?? 0);
        $studentAlumniOverlap = (int) ($payload['studentAlumniOverlap'] ?? 0);

        if ($detailsModel->isAvailable()) {
            $storedStudents = $detailsModel->countByRole('student');
            $storedAlumni = $detailsModel->countByRole('alumni');
            $meta = $detailsModel->latestSyncMeta();
            if ($storedStudents > 0 || $storedAlumni > 0 || is_array($meta)) {
                $snapshotSyncedAt = isset($payload['syncedAt']) ? (string) $payload['syncedAt'] : '';
                $dbSyncedAt = is_array($meta) ? (string) ($meta['syncedAt'] ?? '') : '';
                $snapshotAlumni = count($this->alumniRecordsExcludingStudyingStudents($payload));
                $snapshotStudents = count($this->studyingRecordsFromCampusDirectoryPayload($payload));
                $alumniCount = $snapshotAlumni > 0 ? $snapshotAlumni : $storedAlumni;
                $studentCount = max($storedStudents, $snapshotStudents);

                return [
                    'syncedAt'            => $this->syncTimestampIsoUtc(
                        $this->laterSyncTimestamp($snapshotSyncedAt, $dbSyncedAt)
                    ),
                    'studentRecordCount'  => $studentCount,
                    'alumniRecordCount'   => $alumniCount,
                    'lastSyncReport'      => is_array($payload['lastSyncReport'] ?? null)
                        ? $payload['lastSyncReport']
                        : null,
                    'fetchedStudents'     => $fetchedStudents > 0
                        ? $fetchedStudents
                        : $storedStudents,
                    'fetchedAlumni'       => $fetchedAlumni > 0
                        ? $fetchedAlumni
                        : $storedAlumni,
                    'studentAlumniOverlap' => $studentAlumniOverlap,
                    'recordCount'         => $detailsModel->countByRole('all'),
                    'hasStudentSnapshot'  => $storedStudents > 0,
                    'hasAlumniSnapshot'   => $storedAlumni > 0,
                    'hasSnapshot'         => ($storedStudents + $storedAlumni) > 0,
                    'source'              => 'student_details',
                ];
            }
        }

        $students = $this->studyingRecordsFromCampusDirectoryPayload($payload);
        $alumni = $this->alumniRecordsExcludingStudyingStudents($payload);

        return [
            'syncedAt'            => $this->syncTimestampIsoUtc(
                isset($payload['syncedAt']) ? (string) $payload['syncedAt'] : null
            ),
            'studentRecordCount'  => count($students),
            'alumniRecordCount'   => count($alumni),
            'fetchedStudents'     => $fetchedStudents > 0 ? $fetchedStudents : count($students),
            'fetchedAlumni'        => $fetchedAlumni > 0 ? $fetchedAlumni : count($alumni),
            'studentAlumniOverlap' => $studentAlumniOverlap,
            'recordCount'          => count($students) + count($alumni),
            'hasStudentSnapshot'   => $students !== [],
            'hasAlumniSnapshot'    => $alumni !== [],
            'hasSnapshot'          => $students !== [] || $alumni !== [],
            'source'               => 'legacy_snapshot',
        ];
    }

    /**
     * Pull campus studying students and alumni from AES into local snapshots.
     *
     * @return array<string, mixed>
     */
    public function syncCampusStudyingDirectoryFromAes(string $adminUserId): array
    {
        @set_time_limit(0);
        $this->boostMemoryForAesDirectoryLoad();
        unset(self::$aesDirectoryCache['campus:studRoleStudent']);
        self::$aesAlumniDirectoryCache = [];

        $syncSvc = new StudentDetailsSyncService();
        $detailsModel = new \PMS\Models\StudentDetailsModel();
        $syncedAt = DocumentHelper::now();

        $students = $this->fetchCompleteCampusRecordsForSync('student');
        $studentAdmnos = $this->indexAesAdmnosFromRecords($students);
        $alumni = $this->fetchCompleteCampusRecordsForSync('alumni', $studentAdmnos);
        $alumniForSnapshot = $this->stampAesAlumniRole($alumni);
        $this->writeCampusDirectorySnapshot(
            $students,
            $alumniForSnapshot,
            $adminUserId,
            $syncedAt,
            0,
            [
                'syncedAt'            => $syncedAt,
                'aesStudentsReceived' => count($students),
                'aesAlumniReceived'   => count($alumni),
            ]
        );

        $studentStats = $syncSvc->syncFromAesRecords($students, [
            'syncSource'    => 'admin_campus',
            'studRole'      => 'student',
            'touchSyncedAt' => true,
        ]);

        if ($detailsModel->isAvailable()) {
            $storedStudentAdmnos = $detailsModel->indexStoredStudentAdmnos();
            if ($storedStudentAdmnos !== []) {
                $studentAdmnos = $storedStudentAdmnos;
            }
        }
        $studentAlumniOverlap = $this->countRecordsMatchingAdmnoIndex($alumni, $studentAdmnos);
        $alumniExclusive = $this->filterRecordsExclusiveFromAdmnoIndex($alumni, $studentAdmnos);

        $alumniStats = $syncSvc->syncFromAesRecords($alumni, [
            'syncSource'    => 'admin_campus',
            'studRole'      => 'alumni',
            'touchSyncedAt' => true,
        ]);
        $backfillStats = ['fetched' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0, 'skipped' => 0];
        if ($detailsModel->isAvailable()) {
            $backfillStats = $this->backfillAlumniRecordsMissingFromDatabase(
                $syncSvc,
                $detailsModel,
                $studentAdmnos
            );
        }

        $merged = $syncSvc->mergeSyncStats([$studentStats, $alumniStats, $backfillStats]);
        $directoryMarkStats = ['marked' => 0, 'alreadyMarked' => 0, 'missing' => 0];
        if ($detailsModel->isAvailable()) {
            $merged['registrationRefresh'] = $detailsModel->refreshRegistrationStatuses();
            $merged['roleReconcile'] = $detailsModel->reconcileMisclassifiedStudRoles($students, $alumni);
            $merged['staleAlumniReconcile'] = $detailsModel->reconcileStaleAlumniRows($alumni);
            $directoryMarkStats = $detailsModel->markAesAlumniDirectoryFromRecords($alumni);
        }

        $studentCount = $detailsModel->isAvailable() ? $detailsModel->countByRole('student') : count($students);
        $alumniCount = $detailsModel->isAvailable()
            ? $detailsModel->countByRole('alumni')
            : count($alumniForSnapshot);
        $roleBreakdown = $detailsModel->isAvailable() ? $detailsModel->countGroupedByStudRole() : [];
        $diagnostics = $detailsModel->isAvailable() ? $detailsModel->directoryCountDiagnostics() : [];

        $lastSyncReport = [
            'syncedAt'                 => $syncedAt,
            'aesRecordsReceived'       => count($students) + count($alumni),
            'aesStudentsReceived'      => count($students),
            'aesAlumniReceived'        => count($alumni),
            'aesAlumniExclusive'       => count($alumniExclusive),
            'aesCanonicalOverlap'      => $studentAlumniOverlap,
            'inserted'                 => (int) ($merged['inserted'] ?? 0),
            'updated'                  => (int) ($merged['updated'] ?? 0),
            'unchanged'                => (int) ($merged['unchanged'] ?? 0),
            'skipped'                  => (int) ($merged['skipped'] ?? 0),
            'skippedEmptyAdmno'        => (int) ($merged['skippedEmptyAdmno'] ?? 0),
            'skippedRetainedAsStudent' => (int) ($merged['skippedRetainedAsStudent'] ?? 0),
            'markedAesAlumniDirectory' => (int) ($merged['markedAesAlumniDirectory'] ?? 0)
                + (int) ($directoryMarkStats['marked'] ?? 0),
            'directoryMark'            => $directoryMarkStats,
            'failed'                   => (int) ($merged['failed'] ?? 0),
            'storedStudents'           => $studentCount,
            'storedAlumni'             => $alumniCount,
            'storedTotal'              => $studentCount + $alumniCount,
            'roleBreakdown'            => $roleBreakdown,
            'diagnostics'              => $diagnostics,
            'passes'                   => $merged['passes'] ?? [],
            'roleReconcile'            => $merged['roleReconcile'] ?? null,
            'staleAlumniReconcile'     => $merged['staleAlumniReconcile'] ?? null,
            'backfill'                 => $backfillStats,
            'diagnosis'                => $this->diagnoseAlumniSyncGap(
                count($alumni),
                count($alumniExclusive),
                $studentAlumniOverlap,
                $alumniCount,
                (int) ($merged['skippedRetainedAsStudent'] ?? 0),
                (int) ($merged['skippedEmptyAdmno'] ?? 0),
                (int) ($merged['failed'] ?? 0)
            ),
        ];

        $this->writeCampusDirectorySnapshot(
            $students,
            $alumniForSnapshot,
            $adminUserId,
            $syncedAt,
            $studentAlumniOverlap,
            $lastSyncReport
        );
        $directoryTable = new \PMS\Models\StudentDirectoryTable();
        if ($directoryTable->ensure()) {
            $directoryTable->replaceFromAesRecords($students, $alumniForSnapshot, $syncedAt);
            $directoryCounts = $directoryTable->counts();
            $studentCount = $directoryCounts['student'];
            $alumniCount = $directoryCounts['alumni'];
        }
        unset(self::$aesDirectoryCache['campus:studRoleStudent']);
        self::$aesAlumniDirectoryCache = [];

        return [
            'syncedAt'           => $this->syncTimestampIsoUtc($syncedAt),
            'studentRecordCount' => $studentCount,
            'alumniRecordCount'  => $alumniCount,
            'recordCount'        => $studentCount + $alumniCount,
            'fetchedStudents'      => count($students),
            'fetchedAlumni'        => count($alumni),
            'studentAlumniOverlap' => $studentAlumniOverlap,
            'fetched'              => (int) ($merged['fetched'] ?? 0),
            'inserted'             => (int) ($merged['inserted'] ?? 0),
            'updated'              => (int) ($merged['updated'] ?? 0),
            'unchanged'            => (int) ($merged['unchanged'] ?? 0),
            'failed'               => (int) ($merged['failed'] ?? 0),
            'skipped'              => (int) ($merged['skipped'] ?? 0),
            'durationMs'           => (int) ($merged['durationMs'] ?? 0),
            'source'               => $detailsModel->isAvailable() ? 'student_details' : 'legacy_snapshot',
            'syncReport'           => $lastSyncReport,
        ];
    }

    /**
     * Pass-out year slices. A single stud_role=Alumni response is capped, so a few
     * alumni only appear when the same query is repeated per calendar year.
     *
     * @param callable(list<array<string, mixed>>, bool, bool): void $appendBatch
     */
    private function supplementAlumniByCalendarYear(AesApiService $api, callable $appendBatch): void
    {
        $end = (int) (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y');
        $start = $end - 15;
        for ($year = $end; $year >= $start; $year--) {
            try {
                $batch = $api->fetchAllStudInfo4Placement([
                    'stud_role' => 'Alumni',
                    'stud_year' => (string) $year,
                ], true, false);
            } catch (\Throwable) {
                continue;
            }
            if ($batch !== []) {
                $appendBatch($batch, false, true);
            }
        }
    }

    /**
     * Stored sync times are UTC without a timezone suffix.
     */
    private function syncTimestampIsoUtc(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function laterSyncTimestamp(string $left, string $right): string
    {
        $left = trim($left);
        $right = trim($right);
        $leftTs = $this->syncTimestampUnix($left);
        $rightTs = $this->syncTimestampUnix($right);
        if ($rightTs > $leftTs) {
            return $right;
        }

        return $left !== '' ? $left : $right;
    }

    private function syncTimestampUnix(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Campus-wide AES master fetch for Sync from AES — full records, all departments merged.
     *
     * @param 'student'|'alumni' $syncStudRole
     * @return list<array<string, mixed>>
     */
    /**
     * @param array<string, true> $authoritativeStudentAdmnos
     * @return list<array<string, mixed>>
     */
    private function fetchCompleteCampusRecordsForSync(
        string $syncStudRole,
        array $authoritativeStudentAdmnos = []
    ): array {
        $api = $this->aesApiForCampusDirectorySync();
        $roleValues = $syncStudRole === 'alumni'
            ? $this->aesAlumniStudRoleParamValues()
            : $this->aesStudyingStudRoleParamValues();
        $directoryList = $syncStudRole === 'alumni';

        $merged = [];
        $seen = [];
        $appendBatch = function (
            array $records,
            bool $residualAlumniPass = false,
            bool $fromAlumniRoleQuery = false
        ) use (
            &$merged,
            &$seen,
            $syncStudRole,
            $authoritativeStudentAdmnos
        ): void {
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if ($fromAlumniRoleQuery && $syncStudRole === 'alumni') {
                    // AES alumni list includes these rows even when the payload still says Student.
                    $record['stud_role'] = 'Alumni';
                    $record['studRole'] = 'alumni';
                } elseif ($residualAlumniPass) {
                    if (!AesApiService::qualifiesAsResidualAlumniRecord($record, $authoritativeStudentAdmnos)) {
                        continue;
                    }
                } elseif ($syncStudRole === 'alumni'
                    && $authoritativeStudentAdmnos !== []
                    && AesApiService::qualifiesAsResidualAlumniRecord($record, $authoritativeStudentAdmnos)) {
                    // dept/class roster rows not in the studying-student set
                } elseif (!$this->recordQualifiesForSyncPass($record, $syncStudRole)) {
                    continue;
                }
                $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
                if ($key === '' && $syncStudRole === 'alumni') {
                    $key = $this->alumniFallbackIdentity($record);
                }
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $record;
            }
        };

        $fetchParams = function (array $baseParams) use (
            $api,
            $roleValues,
            $appendBatch,
            $directoryList
        ): void {
            foreach ($roleValues as $role) {
                try {
                    $batch = $api->fetchAllStudInfo4Placement(
                        array_merge($baseParams, ['stud_role' => $role]),
                        $directoryList,
                        false,
                        $directoryList
                    );
                    if ($batch === [] && !$directoryList) {
                        $batch = $api->fetchAllStudInfo4Placement(
                            array_merge($baseParams, ['stud_role' => $role]),
                            true,
                            false
                        );
                    }
                    if ($batch !== []) {
                        $appendBatch($batch, false, $directoryList);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
            if ($roleValues === []) {
                try {
                    $appendBatch(
                        $api->fetchAllStudInfo4Placement($baseParams, $directoryList, false),
                        false,
                        $directoryList
                    );
                } catch (\Throwable) {
                    // ignore
                }
            }
        };

        $fetchParams([]);

        return $merged;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, true>
     */
    private function indexAesAdmnosFromRecords(array $records): array
    {
        $index = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key !== '') {
                $index[$key] = true;
            }
        }

        return $index;
    }

    /**
     * Canonical aes_admno overlap between two AES record sets (diagnostics only).
     *
     * @param list<array<string, mixed>> $records
     * @param array<string, true> $admnoIndex
     */
    private function countRecordsMatchingAdmnoIndex(array $records, array $admnoIndex): int
    {
        if ($admnoIndex === []) {
            return 0;
        }

        $count = 0;
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key !== '' && isset($admnoIndex[$key])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param array<string, true> $admnoIndex
     * @return list<array<string, mixed>>
     */
    private function filterRecordsExclusiveFromAdmnoIndex(array $records, array $admnoIndex): array
    {
        if ($admnoIndex === []) {
            return array_values($records);
        }

        $out = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key !== '' && isset($admnoIndex[$key])) {
                continue;
            }
            $out[] = $record;
        }

        return $out;
    }

    /**
     * Discover alumni rows in AES not yet present in student_details at all.
     *
     * @param array<string, true> $studentAdmnos
     * @return array<string, mixed>
     */
    private function backfillAlumniRecordsMissingFromDatabase(
        StudentDetailsSyncService $syncSvc,
        \PMS\Models\StudentDetailsModel $detailsModel,
        array $studentAdmnos
    ): array {
        $existingAll = $detailsModel->indexAllStoredAdmnos();
        $api = $this->aesApiForCampusDirectorySync();
        $missing = [];
        $seen = [];

        $collect = function (array $records) use (&$missing, &$seen, $existingAll, $studentAdmnos): void {
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (AesApiService::normalizeStudRole($record) === 'student') {
                    continue;
                }
                if (AesApiService::looksLikeActiveStudyingClassBatch($record)) {
                    continue;
                }
                $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
                if ($key === '' || isset($seen[$key]) || isset($existingAll[$key]) || isset($studentAdmnos[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $missing[] = $record;
            }
        };

        foreach ($this->aesAlumniStudRoleParamValues() as $role) {
            try {
                $collect($api->fetchAllStudInfo4Placement([
                    'stud_role' => $role,
                ], true, false, true));
            } catch (\Throwable) {
                continue;
            }
        }

        if ($missing === []) {
            return [
                'success'    => true,
                'fetched'    => 0,
                'inserted'   => 0,
                'updated'    => 0,
                'unchanged'  => 0,
                'failed'     => 0,
                'skipped'    => 0,
                'syncSource' => 'admin_campus_backfill',
                'studRole'   => 'alumni',
            ];
        }

        return $syncSvc->syncFromAesRecords($missing, [
            'syncSource'    => 'admin_campus_backfill',
            'studRole'      => 'alumni',
            'touchSyncedAt' => true,
        ]);
    }

    /**
     * @return array{code:string,summary:string}
     */
    private function diagnoseAlumniSyncGap(
        int $aesAlumniReceived,
        int $aesAlumniExclusive,
        int $aesCanonicalOverlap,
        int $storedAlumni,
        int $skippedRetainedAsStudent,
        int $skippedEmptyAdmno,
        int $failed
    ): array {
        if ($storedAlumni >= $aesAlumniExclusive && $aesAlumniExclusive > 0) {
            return [
                'code'    => 'OK',
                'summary' => 'Stored alumni matches AES-exclusive alumni population.',
            ];
        }

        if ($aesAlumniReceived > 0 && $storedAlumni < $aesAlumniExclusive) {
            if ($failed > 0) {
                return [
                    'code'    => 'D',
                    'summary' => 'AES alumni were received but insert/upsert failed for some rows.',
                ];
            }
            if ($skippedEmptyAdmno > 0) {
                return [
                    'code'    => 'D',
                    'summary' => 'AES alumni rows were skipped because aes_admno could not be resolved.',
                ];
            }

            return [
                'code'    => 'A',
                'summary' => 'AES alumni were fetched but not all exclusive alumni rows are stored in student_details.',
            ];
        }

        if ($aesCanonicalOverlap > 0 && $skippedRetainedAsStudent > 0) {
            return [
                'code'    => 'D',
                'summary' => 'AES returned alumni rows that share admission numbers with studying students; those rows were retained as students during upsert.',
            ];
        }

        if ($aesAlumniReceived <= $storedAlumni) {
            return [
                'code'    => 'B',
                'summary' => 'Stored alumni count exceeds or matches fetched AES alumni; inspect API count source.',
            ];
        }

        return [
            'code'    => 'A',
            'summary' => 'AES alumni fetch is incomplete or not fully imported into student_details.',
        ];
    }

    /**
     * Class batches from AES field labels — fills alumni gaps beyond capped directory responses.
     *
     * @param array<string, true> $authoritativeStudentAdmnos
     * @param callable(array<int, array<string, mixed>>, bool): void $appendBatch
     */
    private function supplementAlumniFromKnownClassBatches(
        AesApiService $api,
        callable $appendBatch,
        array $authoritativeStudentAdmnos = []
    ): void {
        $programmes = [];
        foreach (DepartmentProgrammeCatalog::groups() as $group) {
            foreach ($group['programmes'] ?? [] as $programme) {
                $code = trim((string) ($programme['code'] ?? ''));
                if ($code !== '') {
                    $programmes[$code] = true;
                }
            }
        }

        $maxFetches = (int) (
            $_ENV['AES_ALUMNI_CLASS_FETCH_MAX']
            ?? getenv('AES_ALUMNI_CLASS_FETCH_MAX')
            ?: 0
        );
        $fetched = 0;
        foreach ($this->campusParentDeptAesIds() as $aesId) {
            foreach (array_keys($programmes) as $programme) {
                try {
                    $batches = $api->fetchPlacementClassBatches($aesId, $programme);
                } catch (\Throwable) {
                    continue;
                }
                foreach ($batches as $batch) {
                    if ($maxFetches > 0 && $fetched >= max(100, min(10000, $maxFetches))) {
                        return;
                    }
                    $batch = trim((string) $batch);
                    if ($batch === '') {
                        continue;
                    }
                    try {
                        $records = $api->fetchClassStudInfo4Placement($aesId, $programme, $batch, true);
                    } catch (\Throwable) {
                        continue;
                    }
                    if ($records === []) {
                        continue;
                    }
                    $appendBatch($records);
                    $fetched++;
                }
            }
        }
    }

    /**
     * Every AES dept roster row not in the studying-student set (fills gap to campus total).
     *
     * @param array<string, true> $authoritativeStudentAdmnos
     * @param callable(array<int, array<string, mixed>>, bool): void $appendBatch
     */
    private function supplementAlumniResidualFromDeptDirectories(
        AesApiService $api,
        callable $appendBatch,
        array $authoritativeStudentAdmnos
    ): void {
        foreach ($this->campusParentDeptAesIds() as $aesId) {
            try {
                $records = $api->fetchAllStudInfo4Placement(['stud_deptcode' => $aesId], true, false);
            } catch (\Throwable) {
                continue;
            }
            if ($records !== []) {
                $appendBatch($records, true);
            }
        }
    }

    /**
     * Last-resort alumni pass: every dept roster row with a canonical admno not in the studying set.
     *
     * @param array<string, true> $authoritativeStudentAdmnos
     * @param callable(array<int, array<string, mixed>>, bool): void $appendBatch
     */
    private function supplementAlumniFromUnfilteredDeptRosters(
        AesApiService $api,
        callable $appendBatch,
        array $authoritativeStudentAdmnos
    ): void {
        foreach ($this->campusParentDeptAesIds() as $aesId) {
            try {
                $records = $api->fetchAllStudInfo4Placement(['stud_deptcode' => $aesId], true, false);
            } catch (\Throwable) {
                continue;
            }
            $supplement = [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $admno = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
                if ($admno === '' || isset($authoritativeStudentAdmnos[$admno])) {
                    continue;
                }
                if (AesApiService::normalizeStudRole($record) === 'student') {
                    continue;
                }
                if (AesApiService::looksLikeActiveStudyingClassBatch($record)) {
                    continue;
                }
                $supplement[] = $record;
            }
            if ($supplement !== []) {
                $appendBatch($supplement);
            }
        }
    }

    /**
     * Per-programme alumni fetch — AES campus-wide stud_role=Alumni responses are often capped (~6500).
     *
     * @param list<string> $roleValues
     * @param callable(list<array<string, mixed>>): void $appendBatch
     */
    private function fetchAlumniScopedByProgramme(
        AesApiService $api,
        string $deptAesId,
        array $roleValues,
        callable $appendBatch,
        bool $directoryList
    ): void {
        $deptAesId = trim($deptAesId);
        if ($deptAesId === '') {
            return;
        }

        $programmes = [];
        foreach (DepartmentProgrammeCatalog::groups() as $group) {
            foreach ($group['programmes'] ?? [] as $programme) {
                $code = trim((string) ($programme['code'] ?? ''));
                if ($code !== '') {
                    $programmes[$code] = true;
                }
            }
        }

        foreach (array_keys($programmes) as $programme) {
            foreach ($roleValues as $role) {
                try {
                    $batch = $api->fetchAllStudInfo4Placement([
                        'stud_deptcode' => $deptAesId,
                        'stud_role'      => $role,
                        'stud_course'    => $programme,
                    ], $directoryList, false);
                    if ($batch !== []) {
                        $appendBatch($batch);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }
    }

    /**
     * Alumni missing from stud_role=Alumni queries but visible on dept directories with pass-out hints.
     */
    private function supplementAlumniFromDeptPassOutRecords(AesApiService $api, callable $appendBatch): void
    {
        foreach ($this->campusParentDeptAesIds() as $aesId) {
            try {
                $records = $api->fetchAllStudInfo4Placement(['stud_deptcode' => $aesId], true, false);
            } catch (\Throwable) {
                continue;
            }
            $supplement = [];
            foreach ($records as $record) {
                if (!is_array($record) || !AesApiService::qualifiesAsAlumniFromDeptScan($record)) {
                    continue;
                }
                $supplement[] = $record;
            }
            if ($supplement !== []) {
                $appendBatch($supplement);
            }
        }
    }

    /**
     * Class-scoped getStudInfo4Placement for discovered alumni batches (fills gaps in getAllStudInfo4Placement).
     */
    /**
     * @param callable(array<int, array<string, mixed>>, bool): void $appendBatch
     * @param array<string, true> $authoritativeStudentAdmnos
     */
    private function supplementAlumniFromClassBatchFetches(
        AesApiService $api,
        callable $appendBatch,
        array $authoritativeStudentAdmnos = []
    ): void {
        $batchKeys = [];
        foreach ($this->campusParentDeptAesIds() as $aesId) {
            try {
                $records = $api->fetchAllStudInfo4Placement(['stud_deptcode' => $aesId], true, false);
            } catch (\Throwable) {
                continue;
            }
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $admno = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
                if ($admno !== '' && isset($authoritativeStudentAdmnos[$admno])) {
                    continue;
                }
                if (AesApiService::looksLikeActiveStudyingClassBatch($record)) {
                    continue;
                }
                $batch = trim((string) ($record['stud_class'] ?? $record['classBatch'] ?? ''));
                if ($batch === '') {
                    continue;
                }
                $programme = DepartmentProgrammeCatalog::resolveProgrammeCode((string) (
                    $record['stud_course']
                    ?? $record['stud_cource_short']
                    ?? $record['programme']
                    ?? ''
                ));
                $sig = strtoupper($aesId . '|' . $programme . '|' . $batch);
                $batchKeys[$sig] = ['dept' => $aesId, 'programme' => $programme, 'batch' => $batch];
            }
        }

        $maxFetches = (int) (
            $_ENV['AES_ALUMNI_CLASS_FETCH_MAX']
            ?? getenv('AES_ALUMNI_CLASS_FETCH_MAX')
            ?: 0
        );
        if ($maxFetches > 0) {
            $maxFetches = max(100, min(10000, $maxFetches));
        }
        $fetched = 0;
        foreach ($batchKeys as $entry) {
            if ($maxFetches > 0 && $fetched >= $maxFetches) {
                break;
            }
            $records = $api->fetchClassStudInfo4Placement(
                (string) $entry['dept'],
                (string) $entry['programme'],
                (string) $entry['batch'],
                true
            );
            if ($records === []) {
                continue;
            }
            $appendBatch($records);
            $fetched++;
        }
    }

    /** Extended-timeout AES client for campus directory sync (many dept calls). */
    private function aesApiForCampusDirectorySync(): AesApiService
    {
        $syncTimeout = max(120, min(600, (int) (
            $_ENV['AES_SYNC_TIMEOUT']
            ?? getenv('AES_SYNC_TIMEOUT')
            ?: 300
        )));
        $_ENV['AES_API_TIMEOUT'] = (string) $syncTimeout;
        putenv('AES_API_TIMEOUT=' . $syncTimeout);

        return new AesApiService();
    }

    /**
     * @param array<string, mixed> $record
     * @param 'student'|'alumni' $syncStudRole
     */
    private function recordQualifiesForSyncPass(array $record, string $syncStudRole): bool
    {
        if ($syncStudRole === 'alumni') {
            if (AesApiService::normalizeStudRole($record) === 'student') {
                return false;
            }

            return AesApiService::qualifiesAsAlumniDirectoryRecord($record)
                || AesApiService::qualifiesAsAlumniByHeuristics($record)
                || AesApiService::qualifiesAsAlumniFromDeptScan($record);
        }

        $role = AesApiService::normalizeStudRole($record);
        if ($role === 'alumni') {
            return false;
        }

        return $this->isAesStudyingStudent($record);
    }

    /**
     * Final-year students for a scope: campus-wide (admin) or department (PO/staff).
     * Merges AES directory rows with PlaceHub students so policyAccepted is accurate.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listFinalYearStudentsForScope(array $ctx, ?string $query = null): array
    {
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        if (!$campusWide && empty($ctx['departmentId'])) {
            return [];
        }

        $byAdmno = [];
        $staffAssigned = !empty($ctx['staffScope']) ? StaffContext::assignedClassBatches($ctx) : [];
        $aesRows = !empty($ctx['staffScope']) && $staffAssigned !== []
            ? $this->listStaffClassRosterRows($ctx)
            : $this->listStudentsFromAesDirectory($ctx);
        foreach ($aesRows as $row) {
            $key = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
            if ($key === '') {
                continue;
            }
            $byAdmno[$key] = $row;
        }

        $localRows = !empty($ctx['staffScope']) && $staffAssigned !== []
            ? $this->listLocalStaffClassRosterRows($ctx)
            : $this->listFinalYearFromStudentTable($ctx);
        foreach ($localRows as $row) {
            $key = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
            if ($key === '') {
                continue;
            }
            if (!isset($byAdmno[$key])) {
                $byAdmno[$key] = $row;
                continue;
            }
            $byAdmno[$key] = $this->mergeFinalYearListRows($byAdmno[$key], $row);
        }

        $rows = array_values($byAdmno);
        if (!empty($ctx['staffScope']) && $staffAssigned !== []) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => StaffContext::classBatchMatchesAssigned(
                    StaffContext::studentClassBatch($row),
                    $staffAssigned
                )
            ));
        }
        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        $rows = array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->rowQualifiesForFinalYearStudentsTab($row)
        ));
        foreach ($rows as &$row) {
            $row = $this->enrichFinalYearStudentsTabRow($row);
        }
        unset($row);

        return $this->filterStudentRows($rows, $query);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichFinalYearStudentsTabRow(array $row): array
    {
        $role = $this->resolveRowStudRole($row);
        if ($role === 'student') {
            $row['studRole'] = 'student';
            $row['stud_role'] = 'Student';
        }
        if (!isset($row['registrationStatus']) || $row['registrationStatus'] === '') {
            $row['registrationStatus'] = !empty($row['policyAccepted']) ? 'registered' : 'non_registered';
        }
        if (!array_key_exists('policyAccepted', $row)) {
            $row['policyAccepted'] = ($row['registrationStatus'] ?? '') === 'registered';
        }

        return $row;
    }

    /**
     * Registered / Non-Registered tabs: AES stud_role = student only (never alumni).
     *
     * @param array<string, mixed> $row
     */
    private function rowQualifiesForFinalYearStudentsTab(array $row): bool
    {
        return $this->resolveRowStudRole($row) === 'student';
    }

    /**
     * Resolve AES student vs alumni for Students page tabs.
     *
     * @param array<string, mixed> $row
     */
    private function resolveRowStudRole(array $row): ?string
    {
        $role = AesApiService::normalizeStudRole($row);
        if ($role !== null) {
            return $role;
        }

        $admno = strtoupper(trim((string) ($row['admno'] ?? $row['registerNumber'] ?? '')));
        if ($admno === '') {
            return null;
        }
        if (isset($this->alumniAdmnoIndex()[$admno])) {
            return 'alumni';
        }

        $detailsModel = new \PMS\Models\StudentDetailsModel();
        if ($detailsModel->isAvailable()) {
            $doc = $detailsModel->findByAesAdmno($admno);
            if (is_array($doc)) {
                $storedRole = AesApiService::normalizeStudRole($doc);

                return $storedRole ?? (string) ($doc['studRole'] ?? 'student');
            }
        }

        return 'student';
    }

    /**
     * @return array<string, true>
     */
    private function alumniAdmnoIndex(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }

        $cache = [];
        $detailsModel = new \PMS\Models\StudentDetailsModel();
        if (!$detailsModel->isAvailable()) {
            return $cache;
        }

        foreach ($detailsModel->listDirectoryRecords('', true, 'alumni', \PMS\Models\StudentDetailsModel::LIST_MAX) as $record) {
            $key = strtoupper(trim((string) ($record['admno'] ?? $record['stud_admno'] ?? '')));
            if ($key !== '') {
                $cache[$key] = true;
            }
        }

        return $cache;
    }

    /**
     * Count final-year students for a scope (same AES+local merge as the Students page).
     * Cached briefly so dashboard lite paints stay fast.
     *
     * @param array<string, mixed> $ctx
     */
    public function countFinalYearStudentsForScope(array $ctx): int
    {
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptKey = $campusWide
            ? 'campus'
            : ('dept:' . trim((string) ($ctx['departmentId'] ?? '')));
        if (!empty($ctx['staffScope'])) {
            $batches = StaffContext::assignedClassBatches($ctx);
            sort($batches);
            $deptKey .= ':staff:' . md5(implode('|', $batches));
        }

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms_fy_count_' . md5($deptKey) . '.json';
        $ttlSeconds = 300;
        if (is_file($path)) {
            $age = time() - (int) @filemtime($path);
            if ($age >= 0 && $age < $ttlSeconds) {
                $raw = @file_get_contents($path);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && isset($decoded['count'])) {
                    return max(0, (int) $decoded['count']);
                }
            }
        }

        $count = count($this->listFinalYearStudentsForScope($ctx));
        @file_put_contents($path, json_encode(['count' => $count, 'at' => time()]), LOCK_EX);

        return $count;
    }

    /**
     * PlaceHub students in scope (department or campus), merged with AES directory lists.
     *
     * @param array<string, mixed>|null $ctx
     * @return array<int, array<string, mixed>>
     */
    private function listFinalYearFromStudentTable(?array $ctx = null): array
    {
        $studentModel = new StudentModel();
        $userModel = new UserModel();
        $deptModel = new DepartmentModel();

        $departments = [];
        foreach ($deptModel->findAll([], 400) as $d) {
            $departments[(string) $d['_id']] = $d;
        }

        $campusWide = $ctx === null
            || !empty($ctx['campusWide'])
            || (!empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId']));
        $filter = $campusWide
            ? []
            : PlacementOfficerContext::studentCollectionFilter($ctx ?? []);

        $students = $studentModel->findAll($filter, 10000);
        $userIds = [];
        foreach ($students as $student) {
            $uid = trim((string) ($student['userId'] ?? ''));
            if ($uid !== '') {
                $userIds[$uid] = true;
            }
        }
        $usersById = $userModel->findByIds(array_keys($userIds));

        $rows = [];
        foreach ($students as $student) {
            if (!$campusWide && !empty($ctx['staffScope']) && !StaffContext::studentMatchesScope($student, $ctx)) {
                continue;
            }

            $admno = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
            if ($admno === '' || !preg_match('/^[A-Z0-9]{4,20}$/', $admno)) {
                continue;
            }
            if (isset($this->alumniAdmnoIndex()[$admno])) {
                continue;
            }
            $userId = (string) ($student['userId'] ?? '');
            $user = $userId !== '' ? ($usersById[$userId] ?? null) : null;
            if (is_array($user)) {
                $role = (string) ($user['role'] ?? '');
                if ($role !== '' && $role !== 'student') {
                    continue;
                }
                if (($user['status'] ?? '') === 'blocked') {
                    continue;
                }
            }

            $deptId = (string) ($student['departmentId'] ?? '');
            $dept = $departments[$deptId] ?? null;
            $row = DocumentHelper::serialize($student) ?? [];
            $row = $this->enrichStudentListRow($row, $student, $user, false);
            $row['admno'] = $admno;
            $row['registerNumber'] = $admno;
            $self = is_array($student['selfPlacement'] ?? null) ? $student['selfPlacement'] : null;
            if ($self !== null) {
                $row['selfPlacement'] = DocumentHelper::serialize($self) ?? $self;
                if (($student['placed'] ?? false) !== true && (string) ($self['status'] ?? '') === 'pending') {
                    $row['placementStatus'] = 'pending_placement';
                }
            }
            if (($student['placed'] ?? false) === true) {
                $row['placed'] = true;
                $row['placementStatus'] = 'placed';
            }
            $row['department'] = $dept ? [
                'id'   => (string) $dept['_id'],
                'name' => $dept['name'] ?? '',
                'code' => $dept['code'] ?? '',
            ] : ($row['department'] ?? null);
            if (!$this->isPlacementStudentListCandidate($student, $user, $row, false)) {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $student
     */
    private function isLocalFinalYearStudyingStudent(array $student): bool
    {
        $batch = strtoupper(trim((string) ($student['classBatch'] ?? '')));
        $hint = strtoupper(trim(implode(' ', array_filter([
            $batch,
            (string) ($student['programme'] ?? ''),
            (string) ($student['branch'] ?? ''),
            (string) ($student['departmentCode'] ?? ''),
            is_array($student['department'] ?? null)
                ? (string) (($student['department']['code'] ?? '') . ' ' . ($student['department']['name'] ?? ''))
                : '',
            is_array($student['personal'] ?? null) ? (string) ($student['personal']['course'] ?? '') : '',
        ]))));
        if ($batch === '') {
            // Placement Cell students without a batch are usually final-year/outgoing.
            return true;
        }

        return $this->looksLikeFinalYearClassBatch($batch, $hint);
    }

    /**
     * Whether a stud_class / classBatch label represents a final-year outgoing cohort.
     */
    public function isFinalYearClassBatch(string $batch, string $programmeHint = ''): bool
    {
        return $this->looksLikeFinalYearClassBatch($batch, $programmeHint);
    }

    /**
     * Detect PG / MCA programmes even when labels are glued (MCA2025-27-S3, MCA Regular).
     */
    private function isPgPlacementProgramme(string $text): bool
    {
        $text = strtoupper(trim($text));
        if ($text === '') {
            return false;
        }

        return preg_match(
            '/(?:^|[^A-Z])(?:IN)?MCA(?:REG)?(?=\d|[^A-Z]|$)|(?:^|[^A-Z])(?:MBA|M\.?TECH|MTECH|MCAR|PG)(?=\d|[^A-Z]|$)/',
            $text
        ) === 1;
    }

    private function placementProgrammeCode(string $text): string
    {
        $normalized = DepartmentProgrammeCatalog::normalizeCode($text);
        if ($normalized === '') {
            return '';
        }

        // Prefer catalog resolve for exact programme/alias tokens.
        $resolved = DepartmentProgrammeCatalog::resolveProgrammeCode($normalized);
        if (in_array($resolved, ['BCA', 'MCA', 'INMCA'], true)) {
            return $resolved;
        }

        // Longer Integrated-MCA markers before bare MCA (MCAINT contains MCA).
        foreach (['MCAINT', 'INMCA', 'INTMCA', 'IMCA', 'DDMCA'] as $code) {
            if (str_contains($normalized, $code)) {
                return 'INMCA';
            }
        }
        if (str_contains($normalized, 'BCA')) {
            return 'BCA';
        }
        if (str_contains($normalized, 'MCA')) {
            return 'MCA';
        }

        return '';
    }

    private function looksLikeFinalYearClassBatch(string $batch, string $programmeHint = ''): bool
    {
        $batch = strtoupper(trim($batch));
        $programmeHint = strtoupper(trim($programmeHint));
        if ($batch === '') {
            return false;
        }
        if (preg_match('/\b(FINAL|OUTGOING|PASS.?OUT|PLACEMENT)\b/', $batch) === 1) {
            return true;
        }

        $programmeCode = $this->placementProgrammeCode($batch . ' ' . $programmeHint);
        $isPg = $this->isPgPlacementProgramme($batch . ' ' . $programmeHint);
        $finalSemesterStart = match ($programmeCode) {
            'BCA' => 5,
            'MCA' => 3,
            'INMCA' => 9,
            default => $isPg ? 3 : 7,
        };

        if (preg_match('/(?:^|[^A-Z0-9])S(10|[1-9])(?:[^A-Z0-9]|$)/', $batch, $m) === 1
            || preg_match('/\bS(10|[1-9])\b/', $batch, $m) === 1) {
            $sem = (int) $m[1];
            return $sem >= $finalSemesterStart;
        }

        if (preg_match('/\b(SEM(?:ESTER)?[\s\-]*(10|[1-9]))\b/', $batch, $m) === 1) {
            $sem = (int) ($m[2] ?? 0);
            return $sem >= $finalSemesterStart;
        }

        // Year-range batches like MCA2025-27 / 2023-27 without semester.
        // Previous logic treated *any* year-range as final-year, which could surface older outgoing batches.
        // Tighten by checking the end-year against the current year window.
        if (preg_match('/20\d{2}\s*[-–]\s*(\d{2,4})/', $batch, $m) === 1) {
            $endRaw = trim((string) ($m[1] ?? ''));
            if ($endRaw !== '') {
                $endYear = strlen($endRaw) === 2 ? (2000 + (int) $endRaw) : (int) $endRaw;
                $nowYear = (int) date('Y');
                // Allow the "final year" window to include batches completing in current year,
                // and (for late academic cycles) the next year.
                if ($endYear >= $nowYear && $endYear <= ($nowYear + 1)) {
                    return true;
                }
            }
        }

        if ($isPg && preg_match('/REGULAR/', $batch . ' ' . $programmeHint) === 1) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $aesRow
     * @param array<string, mixed> $localRow
     * @return array<string, mixed>
     */
    private function mergeFinalYearListRows(array $aesRow, array $localRow): array
    {
        foreach (['displayName', 'classBatch', 'collegeEmail', 'personalEmail', 'phone', 'photoUrl', 'photo', 'academic', 'department', 'departmentCode', 'departmentName', 'year', 'semester'] as $field) {
            $aesVal = $aesRow[$field] ?? null;
            $localVal = $localRow[$field] ?? null;
            $aesEmpty = $aesVal === null || $aesVal === '' || $aesVal === [];
            if ($aesEmpty && $localVal !== null && $localVal !== '' && $localVal !== []) {
                $aesRow[$field] = $localVal;
            }
        }
        if (empty($aesRow['user']) && !empty($localRow['user'])) {
            $aesRow['user'] = $localRow['user'];
        }
        if (!empty($localRow['_id']) && empty($aesRow['aesOnly'])) {
            $aesRow['_id'] = $localRow['_id'];
            $aesRow['id'] = $localRow['id'] ?? $localRow['_id'];
            unset($aesRow['aesOnly'], $aesRow['isNew']);
        }
        $policyModel = new PlacementPolicySettingsModel();
        if (is_array($localRow) && $localRow !== []) {
            $registration = $policyModel->registrationState($localRow);
            $aesRow['policyAccepted'] = !empty($registration['policyAccepted']);
            $aesRow['placementPolicyAccepted'] = !empty($registration['placementPolicyAccepted']);
            $aesRow['internshipPolicyAccepted'] = !empty($registration['internshipPolicyAccepted']);
            $aesRow['policyRegistrationRequired'] = !empty($registration['policyRegistrationRequired']);
            $aesRow['registrationStatus'] = !empty($registration['policyAccepted'])
                ? 'registered'
                : 'non_registered';
            if (!empty($localRow['policyAcceptedAt'])) {
                $aesRow['policyAcceptedAt'] = $localRow['policyAcceptedAt'];
            }
        }
        // Keep local self-placement pending/approved state on AES-merged directory rows.
        if (!empty($localRow['selfPlacement']) && is_array($localRow['selfPlacement'])) {
            $aesRow['selfPlacement'] = $localRow['selfPlacement'];
            $selfStatus = (string) ($localRow['selfPlacement']['status'] ?? '');
            if ($selfStatus === 'pending' && empty($aesRow['placed']) && empty($localRow['placed'])) {
                $aesRow['placementStatus'] = 'pending_placement';
            }
        }
        if (array_key_exists('placed', $localRow)) {
            $aesRow['placed'] = !empty($localRow['placed']);
            if (!empty($localRow['placed'])) {
                $aesRow['placementStatus'] = 'placed';
            }
        }
        if (!empty($localRow['placementStatus'])) {
            $aesRow['placementStatus'] = $localRow['placementStatus'];
        }

        return $aesRow;
    }

    /**
     * Staff/admin directory from AES getAllStudInfo4Placement (studying students),
     * merged with local PlaceHub student fields.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    private function listStudentsFromAesDirectory(array $ctx): array
    {
        $this->boostMemoryForAesDirectoryLoad();
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $records = $this->fetchAesDirectoryRecords($deptAesId, $campusWide, $ctx);
        if ($records === []) {
            return [];
        }

        $localByKey = $this->indexLocalStudentsForAesMerge($ctx);
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $staffBatches = !empty($ctx['staffScope']) && empty($ctx['placementRegistryWide'])
            ? StaffContext::assignedClassBatches($ctx)
            : [];
        $rows = [];
        $seenAdmno = [];

        foreach ($records as $record) {
            if (!$this->isAesStudyingStudent($record)) {
                continue;
            }

            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }

            // Placement directory keys on AES student-table admno.
            $admno = strtoupper(trim((string) (
                $record['admno']
                ?? $record['stud_admno']
                ?? ''
            )));
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            if ($admno === '') {
                continue;
            }
            if (isset($seenAdmno[$admno])) {
                continue;
            }

            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            if ($staffBatches !== [] && !StaffContext::classBatchMatchesAssigned(
                StaffContext::studentClassBatch($row),
                $staffBatches
            )) {
                continue;
            }
            if (!$this->isPlacementStudentListCandidate(
                is_array($local) ? $local : ['registerNumber' => $admno],
                null,
                $row,
                false
            )) {
                continue;
            }
            $seenAdmno[$admno] = true;
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        return $rows;
    }

    /**
     * Department-wide studying roster for staff Placements &amp; Higher Ed (all batches/branches).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listStudyingStudentsForPlacementRegistry(array $ctx): array
    {
        return $this->listStudentsFromAesDirectory(array_merge($ctx, ['placementRegistryWide' => true]));
    }

    /**
     * Department-wide alumni roster for staff Placements &amp; Higher Ed.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listAlumniStudentsForPlacementRegistry(array $ctx): array
    {
        return $this->listAlumniFromAesDirectory(array_merge($ctx, ['placementRegistryWide' => true]));
    }

    /**
     * Campus-wide alumni rows from AES getAllStudInfo4Placement (admin Students → Alumni tab).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCampusAlumniStudents(?string $query = null): array
    {
        return $this->listCampusDirectoryFromTable('alumni', $query);
    }

    /**
     * Alumni / passed-out rows from AES getAllStudInfo4Placement.
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    private function listAlumniFromAesDirectory(array $ctx): array
    {
        $this->boostMemoryForAesDirectoryLoad();
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['staffScope']) && empty($ctx['departmentId'])
        );
        $deptAesId = $campusWide ? '' : (new PlacementFilterService())->resolveParentDeptAesId($ctx);
        $records = $this->fetchAesAlumniDirectoryRecords($deptAesId, $campusWide, $ctx);
        if ($records === []) {
            return [];
        }

        $localByKey = $this->indexLocalStudentsForAesMerge($ctx);
        $dept = is_array($ctx['department'] ?? null) ? $ctx['department'] : null;
        $deptCode = strtoupper(trim((string) ($dept['code'] ?? '')));
        $deptName = trim((string) ($dept['name'] ?? ''));
        $rows = [];
        $seenAdmno = [];

        foreach ($records as $record) {
            if (!$this->recordQualifiesForAlumniTab($record)) {
                continue;
            }

            $recordDept = strtoupper(trim((string) (
                $record['stud_deptcode']
                ?? $record['parentDepartmentCode']
                ?? ''
            )));
            if ($deptAesId !== '' && $recordDept !== '' && $recordDept !== strtoupper($deptAesId)) {
                continue;
            }

            $admno = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($admno === '') {
                $admno = $this->alumniFallbackIdentity($record);
            }
            $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
            if ($admno === '') {
                continue;
            }
            if (isset($seenAdmno[$admno])) {
                continue;
            }

            $local = null;
            foreach ([$admno, $regNo] as $key) {
                if ($key !== '' && isset($localByKey[$key])) {
                    $local = $localByKey[$key];
                    break;
                }
            }

            $row = $this->mapAesDirectoryRecordToListRow($record, $local, $dept, $deptCode, $deptName);
            if ($row === null) {
                continue;
            }
            $seenAdmno[$admno] = true;
            $rows[] = $row;
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => strcasecmp(
                (string) ($a['displayName'] ?? $a['registerNumber'] ?? ''),
                (string) ($b['displayName'] ?? $b['registerNumber'] ?? '')
            )
        );

        foreach ($rows as &$row) {
            $row['studRole'] = 'alumni';
            $row['stud_role'] = 'Alumni';
            unset($row['registrationStatus'], $row['policyAccepted']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Prefer class-scoped AES for staff rosters; full-dept directory blows typical 128MB PHP limits.
     *
     * @param array<string, mixed> $ctx
     * @return list<array<string, mixed>>
     */
    private function resolveAesRecordsForClassList(
        array $ctx,
        string $programme,
        string $batch,
        bool $matchCohort,
        bool $campusWide,
        string $deptAesId
    ): array {
        $useDirectoryOnly = !empty($ctx['placementRegistryWide']);
        if (!$useDirectoryOnly
            && $matchCohort
            && !$campusWide
            && $deptAesId !== ''
            && trim($batch) !== '') {
            $classRows = (new AesApiService())->fetchClassStudInfo4Placement(
                $deptAesId,
                $programme,
                $batch,
                !empty($ctx['placementForceLiveAes'])
            );
            if ($classRows !== []) {
                return $classRows;
            }
        }

        return $matchCohort
            ? $this->fetchAesDirectoryRecordsForProgramme($deptAesId, $programme, $campusWide, $ctx)
            : $this->fetchAesDirectoryRecords($deptAesId, $campusWide, $ctx);
    }

    /** Students page loads full AES directory — raise limit when hosting allows it. */
    private function boostMemoryForAesDirectoryLoad(): void
    {
        $limit = trim((string) ($_ENV['AES_DIRECTORY_MEMORY_LIMIT'] ?? '768M'));
        if ($limit !== '') {
            @ini_set('memory_limit', $limit);
        }
        @ini_set('max_execution_time', '0');
    }

    private function fetchAesDirectoryRecords(string $deptAesId, bool $campusWide, array $ctx = []): array
    {
        $liveRegistry = !empty($ctx['placementRegistryWide']);
        $cacheKey = ($campusWide ? 'campus' : ('dept:' . $deptAesId)) . ':studRoleStudent';
        if ($liveRegistry) {
            $cacheKey .= ':liveReg';
        }
        $forceLive = !empty($ctx['placementForceLiveAes']);
        if ($forceLive) {
            unset(self::$aesDirectoryCache[$cacheKey]);
        } elseif (isset(self::$aesDirectoryCache[$cacheKey])) {
            return self::$aesDirectoryCache[$cacheKey];
        }

        if (!$forceLive && !($liveRegistry && $forceLive)) {
            $detailsModel = new \PMS\Models\StudentDetailsModel();
            if ($detailsModel->isAvailable()) {
                $local = $detailsModel->listDirectoryRecords(
                    $deptAesId,
                    $campusWide,
                    'student',
                    \PMS\Models\StudentDetailsModel::LIST_MAX
                );
                if ($local !== []) {
                    return self::$aesDirectoryCache[$cacheKey] = $local;
                }
            }
        }

        if ($campusWide) {
            $records = ($liveRegistry || $forceLive)
                ? $this->fetchLiveCampusStudyingDirectoryRecords()
                : $this->readCampusStudyingDirectorySnapshotRecords();

            return self::$aesDirectoryCache[$cacheKey] = $records;
        }

        $api = new AesApiService();
        $params = [];
        if ($deptAesId !== '') {
            $params['stud_deptcode'] = $deptAesId;
        }

        return self::$aesDirectoryCache[$cacheKey] = $this->fetchAesStudyingDirectoryRecords($api, $params);
    }

    /**
     * Live AES fetch for admin manual sync (campus-wide, stud_role = Student).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchLiveCampusStudyingDirectoryRecords(): array
    {
        $api = new AesApiService();
        $merged = [];
        $seen = [];
        $append = function (array $records) use (&$merged, &$seen): void {
            foreach ($this->filterAesStudyingDirectoryRecords($records) as $record) {
                $key = strtoupper(trim((string) (
                    $record['admno']
                    ?? $record['stud_admno']
                    ?? $record['registerNumber']
                    ?? $record['registerno']
                    ?? ''
                )));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $record;
            }
        };

        foreach ($this->aesStudyingStudRoleParamValues() as $role) {
            try {
                $append($api->fetchAllStudInfo4Placement(['stud_role' => $role], true));
            } catch (\Throwable) {
                continue;
            }
        }

        foreach ($this->campusParentDeptAesIds() as $aesId) {
            $append($this->fetchAesStudyingDirectoryRecords($api, ['stud_deptcode' => $aesId]));
        }

        return $merged;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCampusStudyingDirectorySnapshotRecords(): array
    {
        $detailsModel = new \PMS\Models\StudentDetailsModel();
        if ($detailsModel->isAvailable()) {
            $rows = $detailsModel->listDirectoryRecords('', true, 'student', \PMS\Models\StudentDetailsModel::LIST_MAX);
            if ($rows !== []) {
                return $rows;
            }
        }

        return $this->studyingRecordsFromCampusDirectoryPayload($this->readCampusDirectorySnapshotPayload());
    }

    private function readCampusAlumniDirectorySnapshotRecords(): array
    {
        $detailsModel = new \PMS\Models\StudentDetailsModel();
        if ($detailsModel->isAvailable()) {
            $rows = $detailsModel->listDirectoryRecords('', true, 'alumni', \PMS\Models\StudentDetailsModel::LIST_MAX);
            if ($rows !== []) {
                return $rows;
            }
        }

        return $this->alumniRecordsFromCampusDirectoryPayload($this->readCampusDirectorySnapshotPayload());
    }

    /**
     * Keep existing studying rows and replace alumni with AES stud_role = Alumni.
     *
     * @param list<array<string, mixed>> $alumniRecords
     */
    private function persistCampusAlumniSnapshot(array $alumniRecords): void
    {
        $payload = $this->readCampusDirectorySnapshotPayload();
        $studying = $this->studyingRecordsFromCampusDirectoryPayload($payload);
        $alumni = $this->stampAesAlumniRole($alumniRecords);
        $this->writeCampusDirectorySnapshot(
            $studying,
            $alumni,
            (string) ($payload['syncedBy'] ?? ''),
            \PMS\Utils\DocumentHelper::now(),
            (int) ($payload['studentAlumniOverlap'] ?? 0),
            is_array($payload['lastSyncReport'] ?? null) ? $payload['lastSyncReport'] : []
        );
    }

    /**
     * Identity for an AES alumni row that has no admission number.
     *
     * @param array<string, mixed> $record
     */
    private function alumniFallbackIdentity(array $record): string
    {
        $parts = [];
        foreach (['stud_name', 'name', 'stud_class', 'classBatch', 'stud_course', 'stud_cource_short', 'stud_deptcode', 'stud_mobiles', 'phone'] as $key) {
            $value = strtoupper(trim((string) ($record[$key] ?? '')));
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        if ($parts === []) {
            return '';
        }

        return 'ALUMNI:' . implode('|', $parts);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function stampAesAlumniRole(array $records): array
    {
        $out = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            if (AesApiService::normalizeStudRole($record) === 'student' && empty($record['noAdmno'])) {
                continue;
            }
            $record['stud_role'] = 'Alumni';
            $record['studRole'] = 'alumni';
            $out[] = $record;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function studyingRecordsFromCampusDirectoryPayload(array $payload): array
    {
        if (isset($payload['studyingRecords']) && is_array($payload['studyingRecords'])) {
            return $payload['studyingRecords'];
        }
        if (isset($payload['records']) && is_array($payload['records'])) {
            return $payload['records'];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function alumniRecordsFromCampusDirectoryPayload(array $payload): array
    {
        return is_array($payload['alumniRecords'] ?? null) ? $payload['alumniRecords'] : [];
    }

    /**
     * Alumni directory without the current studying students.
     * The saved alumni file also contains those students, which is why the tab showed 12389.
     *
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function alumniRecordsExcludingStudyingStudents(array $payload): array
    {
        $records = $this->campusAlumniDirectoryRecords($payload);
        $studentAdmnos = $this->indexAesAdmnosFromRecords(
            $this->studyingRecordsFromCampusDirectoryPayload($payload)
        );
        if ($studentAdmnos === []) {
            return $records;
        }

        $out = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key !== '' && isset($studentAdmnos[$key])) {
                continue;
            }
            $out[] = $record;
        }

        return $out;
    }

    /**
     * Alumni for the admin tab: saved snapshot, then stud_role = alumni rows, then one AES fetch.
     *
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function campusAlumniDirectoryRecords(array $payload): array
    {
        $records = $this->alumniRecordsFromCampusDirectoryPayload($payload);
        if ($records !== []) {
            return $this->mergeMissingNoAdmnoAlumni($records, $payload);
        }

        $stored = (new \PMS\Models\StudentDetailsModel())->listStudRoleDirectoryRecords('alumni');
        if ($stored !== []) {
            return $stored;
        }

        return $this->fetchAndStoreCampusAlumni();
    }

    /**
     * The saved alumni file was built before rows with no admission number were kept.
     * Pull those rows from AES once and append them.
     *
     * @param list<array<string, mixed>> $existing
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function mergeMissingNoAdmnoAlumni(array $existing, array $payload): array
    {
        $report = is_array($payload['lastSyncReport'] ?? null) ? $payload['lastSyncReport'] : [];
        if (!empty($report['noAdmnoMergeAttempted'])) {
            return $existing;
        }
        foreach ($existing as $record) {
            if (is_array($record) && !empty($record['noAdmno'])) {
                return $existing;
            }
        }

        try {
            $fresh = $this->aesApiForCampusDirectorySync()->fetchAllStudInfo4Placement(
                ['stud_role' => 'alumni'],
                true,
                false,
                true
            );
        } catch (\Throwable) {
            return $existing;
        }

        $seen = [];
        foreach ($existing as $record) {
            if (!is_array($record)) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key !== '') {
                $seen[$key] = true;
            }
        }

        $added = [];
        foreach ($fresh as $record) {
            if (!is_array($record) || empty($record['noAdmno'])) {
                continue;
            }
            $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $record['stud_role'] = 'Alumni';
            $record['studRole'] = 'alumni';
            $added[] = $record;
        }

        $report['noAdmnoMergeAttempted'] = true;
        $report['noAdmnoAdded'] = count($added);
        $merged = array_merge($existing, $added);
        try {
            $studying = $this->studyingRecordsFromCampusDirectoryPayload($payload);
            $this->writeCampusDirectorySnapshot(
                $studying,
                $this->stampAesAlumniRole($merged),
                (string) ($payload['syncedBy'] ?? ''),
                (string) ($payload['syncedAt'] ?? \PMS\Utils\DocumentHelper::now()),
                (int) ($payload['studentAlumniOverlap'] ?? 0),
                $report
            );
        } catch (\Throwable) {
            return $merged;
        }

        return $merged;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAndStoreCampusAlumni(): array
    {
        try {
            $records = $this->aesApiForCampusDirectorySync()->fetchAllStudInfo4Placement(
                ['stud_role' => 'alumni'],
                true,
                false,
                true
            );
        } catch (\Throwable) {
            return [];
        }
        if ($records === []) {
            return [];
        }

        foreach ($records as &$record) {
            if (!is_array($record)) {
                continue;
            }
            if (AesApiService::normalizeStudRole($record) !== 'alumni') {
                $record['stud_role'] = 'Alumni';
                $record['studRole'] = 'alumni';
            }
        }
        unset($record);

        try {
            $this->persistCampusAlumniSnapshot($records);
        } catch (\Throwable) {
            // Still show the AES rows when the snapshot file cannot be written.
        }

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private function readCampusDirectorySnapshotPayload(): array
    {
        foreach ([
            $this->campusDirectorySnapshotPath(),
            $this->legacyCampusStudyingDirectorySnapshotPath(),
        ] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $studyingRecords
     * @param list<array<string, mixed>> $alumniRecords
     */
    private function writeCampusDirectorySnapshot(
        array $studyingRecords,
        array $alumniRecords,
        string $adminUserId,
        string $syncedAt,
        int $studentAlumniOverlap = 0,
        array $lastSyncReport = []
    ): void {
        $path = $this->campusDirectorySnapshotPath();
        $payload = [
            'syncedAt'               => $syncedAt,
            'syncedBy'               => $adminUserId,
            'studyingRecords'        => array_values($studyingRecords),
            'alumniRecords'          => array_values($alumniRecords),
            'studentRecordCount'     => count($studyingRecords),
            'alumniRecordCount'      => count($alumniRecords),
            'fetchedStudents'        => count($studyingRecords),
            'fetchedAlumni'          => (int) ($lastSyncReport['aesAlumniReceived'] ?? count($alumniRecords)),
            'studentAlumniOverlap'   => max(0, $studentAlumniOverlap),
            'lastSyncReport'         => $lastSyncReport,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Could not encode AES directory snapshot.');
        }

        if (@file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException('Could not save AES directory snapshot.');
        }
    }

    private function campusDirectorySnapshotPath(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms_aes_campus_directory.json';
    }

    private function legacyCampusStudyingDirectorySnapshotPath(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms_aes_campus_studying_directory.json';
    }

    /**
     * Live AES fetch for admin manual sync (campus-wide, stud_role = Alumni).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchLiveCampusAlumniDirectoryRecords(): array
    {
        $api = new AesApiService();
        $roles = $this->aesAlumniStudRoleParamValues();
        $merged = [];
        $seen = [];
        $append = function (array $records) use (&$merged, &$seen): void {
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (AesApiService::normalizeStudRole($record) !== 'alumni') {
                    $record['stud_role'] = 'Alumni';
                    $record['studRole'] = 'alumni';
                }
                $key = \PMS\Models\StudentDetailsModel::resolveAesAdmno($record);
                if ($key === '') {
                    $key = $this->alumniFallbackIdentity($record);
                }
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $record;
            }
        };

        $fetchWithRole = function (array $baseParams) use ($api, $roles, $append): void {
            foreach ($roles as $role) {
                try {
                    $records = $api->fetchAllStudInfo4Placement(
                        array_merge($baseParams, ['stud_role' => $role]),
                        true,
                        true,
                        true
                    );
                    if ($records !== []) {
                        $append($records);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        };

        $fetchWithRole([]);

        return $merged;
    }

    /**
     * @param array<string, scalar|null> $baseParams
     * @return list<array<string, mixed>>
     */
    private function fetchAesStudyingDirectoryRecords(AesApiService $api, array $baseParams): array
    {
        $merged = [];
        $seen = [];
        $append = function (array $records) use (&$merged, &$seen): void {
            foreach ($this->filterAesStudyingDirectoryRecords($records) as $record) {
                $key = strtoupper(trim((string) (
                    $record['admno']
                    ?? $record['stud_admno']
                    ?? $record['registerNumber']
                    ?? $record['registerno']
                    ?? ''
                )));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $record;
            }
        };

        foreach ($this->aesStudyingStudRoleParamValues() as $role) {
            try {
                $append($api->fetchAllStudInfo4Placement(
                    array_merge($baseParams, ['stud_role' => $role]),
                    true
                ));
            } catch (\Throwable) {
                continue;
            }
        }

        try {
            $append($api->fetchAllStudInfo4Placement($baseParams, true));
        } catch (\Throwable) {
            // ignore
        }

        return $merged;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function filterAesStudyingDirectoryRecords(array $records): array
    {
        $out = [];
        foreach ($records as $record) {
            if (!is_array($record) || !$this->isAesStudyingStudent($record)) {
                continue;
            }
            $out[] = $record;
        }

        return $out;
    }

    /**
     * stud_role query values for current students (AES: Student).
     *
     * @return list<string>
     */
    private function aesStudyingStudRoleParamValues(): array
    {
        $custom = trim((string) getenv('AES_STUDYING_STUD_ROLE'));
        if ($custom !== '') {
            $parts = preg_split('/[,;|]/', $custom) ?: [];
            $out = [];
            foreach ($parts as $part) {
                $part = trim((string) $part);
                if ($part !== '') {
                    $out[] = $part;
                }
            }

            return $out !== [] ? $out : ['Student'];
        }

        return ['Student', 'student'];
    }

    /**
     * stud_role query values for alumni directory (AES: Alumni).
     *
     * @return list<string>
     */
    private function aesAlumniStudRoleParamValues(): array
    {
        $custom = trim((string) getenv('AES_ALUMNI_STUD_ROLE'));
        if ($custom !== '') {
            $parts = preg_split('/[,;|]/', $custom) ?: [];
            $out = [];
            foreach ($parts as $part) {
                $part = trim((string) $part);
                if ($part !== '') {
                    $out[] = $part;
                }
            }

            return $out !== [] ? $out : ['Alumni'];
        }

        return ['alumni'];
    }

    /**
     * Admin Alumni tab / staff alumni filters — AES stud_role = Alumni only.
     *
     * @param array<string, mixed> $record
     */
    private function recordQualifiesForAlumniTab(array $record): bool
    {
        return AesApiService::qualifiesAsAlumniDirectoryRecord($record);
    }

    /**
     * Alumni rows from getAllStudInfo4Placement with stud_role (not the default studying directory).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAesAlumniDirectoryRecords(string $deptAesId, bool $campusWide, array $ctx = []): array
    {
        $liveRegistry = !empty($ctx['placementRegistryWide']);
        $roleKey = implode(',', $this->aesAlumniStudRoleParamValues());
        $cacheKey = ($campusWide ? 'campus' : ('dept:' . $deptAesId)) . ':roles:' . $roleKey;
        if ($liveRegistry) {
            $cacheKey .= ':liveReg';
        }
        $forceLive = !empty($ctx['placementForceLiveAes']);
        if ($forceLive) {
            unset(self::$aesAlumniDirectoryCache[$cacheKey]);
        } elseif (isset(self::$aesAlumniDirectoryCache[$cacheKey])) {
            return self::$aesAlumniDirectoryCache[$cacheKey];
        }

        $api = new AesApiService();
        $roles = $this->aesAlumniStudRoleParamValues();

        $fetchWithRole = function (array $baseParams) use ($api, $roles): array {
            $merged = [];
            $seen = [];
            foreach ($roles as $role) {
                try {
                    $records = $api->fetchAllStudInfo4Placement(
                        array_merge($baseParams, ['stud_role' => $role]),
                        true,
                        true,
                        true
                    );
                    foreach ($records as $record) {
                        if (!is_array($record) || !$this->recordQualifiesForAlumniTab($record)) {
                            continue;
                        }
                        $key = strtoupper(trim((string) (
                            $record['admno']
                            ?? $record['stud_admno']
                            ?? $record['registerNumber']
                            ?? $record['registerno']
                            ?? ''
                        )));
                        if ($key === '' || isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $merged[] = $record;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            return $merged;
        };

        if (!$campusWide) {
            $params = [];
            if ($deptAesId !== '') {
                $params['stud_deptcode'] = $deptAesId;
            }

            return self::$aesAlumniDirectoryCache[$cacheKey] = $fetchWithRole($params);
        }

        $records = $liveRegistry
            ? $this->fetchLiveCampusAlumniDirectoryRecords()
            : $this->readCampusAlumniDirectorySnapshotRecords();

        if ($records === [] && !$liveRegistry) {
            $records = $this->fetchLiveCampusAlumniDirectoryRecords();
            if ($records !== []) {
                try {
                    $this->persistCampusAlumniSnapshot($records);
                } catch (\Throwable) {
                    // Still return the live AES rows if the snapshot file cannot be written.
                }
            }
        }

        return self::$aesAlumniDirectoryCache[$cacheKey] = $records;
    }

    /**
     * @return list<string>
     */
    private function campusParentDeptAesIds(): array
    {
        $ids = [];
        foreach ((new DepartmentModel())->findAll([], 400) as $dept) {
            foreach ([(string) ($dept['aesId'] ?? ''), (string) ($dept['code'] ?? '')] as $candidate) {
                $candidate = trim($candidate);
                if ($candidate !== '' && ctype_digit($candidate)) {
                    $ids[$candidate] = true;
                }
            }
        }

        try {
            foreach ((new AesApiService())->listDepartments() as $row) {
                foreach ([
                    (string) ($row['aesId'] ?? ''),
                    (string) ($row['code'] ?? ''),
                    (string) ($row['deptCode'] ?? ''),
                    (string) ($row['id'] ?? ''),
                ] as $candidate) {
                    $candidate = trim($candidate);
                    if ($candidate !== '' && ctype_digit($candidate)) {
                        $ids[$candidate] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // Keep Mongo/local department AES ids.
        }

        $out = array_map(static fn (int|string $id): string => (string) $id, array_keys($ids));
        sort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * Add fallback rows for summary-only academic values when AES omits the
     * detailed qualification entries needed by the modal table.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $context Student / AES placement hints for current course label
     * @return list<array<string, mixed>>
     */
    private function backfillAcademicQualificationRows(
        array $rows,
        ?float $cgpa,
        ?float $marks10th,
        ?float $marks12th,
        array $context = []
    ): array {
        $aesApi = new AesApiService();
        $has10th = false;
        $has12th = false;
        $hasCgpa = false;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = strtoupper(trim((string) ($row['qualification'] ?? '')));
            if ($label === '') {
                continue;
            }
            if (preg_match('/\b(SSLC|SSC|10TH|10\s*STD|CLASS\s*X|SECONDARY)\b/', $label) === 1) {
                $has10th = true;
            }
            if (preg_match('/\b(HSC|PLUS\s*TWO|PLUS2|12TH|CLASS\s*XII|HIGHER\s*SECONDARY)\b/', $label) === 1) {
                $has12th = true;
            }
            if ($aesApi->isCurrentCgpaQualificationLabel($label)) {
                $hasCgpa = true;
            }
            $mark = isset($row['mark']) && is_numeric($row['mark']) ? (float) $row['mark'] : null;
            $maxMark = isset($row['maxMark']) && is_numeric($row['maxMark']) ? (float) $row['maxMark'] : null;
            if (!$hasCgpa && $mark !== null && $mark > 0 && $mark <= 10 && ($maxMark === null || $maxMark <= 10)) {
                if (!preg_match('/\b(SSLC|SSC|10TH|HSC|12TH|PLUS\s*TWO|BCA|B\.?\s*TECH|M\.?\s*TECH|MBA)\b/', $label)) {
                    $hasCgpa = true;
                }
            }
        }

        if ($marks10th !== null && $marks10th > 0 && !$has10th) {
            $rows[] = [
                'qualification' => 'SSLC / 10th',
                'mark' => $marks10th,
                'percentage' => $marks10th,
            ];
        }
        if ($marks12th !== null && $marks12th > 0 && !$has12th) {
            $rows[] = [
                'qualification' => 'Plus Two / 12th',
                'mark' => $marks12th,
                'percentage' => $marks12th,
            ];
        }
        if ($cgpa !== null && $cgpa > 0 && !$hasCgpa) {
            $rows[] = [
                'qualification' => $aesApi->resolveCurrentProgramQualificationLabel($context),
                'mark' => $cgpa,
                'maxMark' => 10,
            ];
        }

        return $aesApi->relabelCurrentProgramQualificationRows($rows, $context);
    }

    /**
     * Drop alumni / left / transferred students so only currently studying rows remain.
     *
     * @param array<string, mixed> $record
     */
    private function isAesStudyingStudent(array $record): bool
    {
        $role = AesApiService::normalizeStudRole($record);
        if ($role === 'student') {
            return true;
        }
        if ($role === 'alumni') {
            return false;
        }

        $blob = strtolower(trim(implode(' ', array_filter([
            (string) ($record['stud_status'] ?? ''),
            (string) ($record['status'] ?? ''),
            (string) ($record['student_status'] ?? ''),
            (string) ($record['stud_type'] ?? ''),
            (string) ($record['category'] ?? ''),
            (string) ($record['role'] ?? ''),
        ]))));
        if ($blob === '') {
            return true;
        }

        return preg_match(
            '/\b(alumni|alumnus|passed\s*out|passout|graduated|left|dropout|discontinued|transferred|faculty|staff|employee)\b/',
            $blob
        ) !== 1;
    }

    /**
     * Alumni / passed-out rows from getAllStudInfo4Placement (inverse of studying filter).
     *
     * @param array<string, mixed> $record
     */
    private function isAesAlumniDirectoryRecord(array $record): bool
    {
        return AesApiService::qualifiesAsAlumniRecord($record);
    }

    /**
     * Prefer clearly final-year AES rows; keep records with no year/semester so
     * getAllStudInfo4Placement payloads that already omit juniors still appear.
     *
     * @param array<string, mixed> $record
     */
    private function isAesFinalYearStudent(array $record): bool
    {
        $yearRaw = strtolower(trim((string) (
            $record['stud_year']
            ?? $record['year']
            ?? $record['currentYear']
            ?? $record['stud_current_year']
            ?? ''
        )));
        $semesterRaw = strtolower(trim((string) (
            $record['stud_semester']
            ?? $record['semester']
            ?? $record['stud_sem']
            ?? ''
        )));
        $classBatch = trim((string) (
            $record['stud_class']
            ?? $record['classBatch']
            ?? ''
        ));
        $courseHint = trim(implode(' ', array_filter([
            (string) ($record['stud_course'] ?? ''),
            (string) ($record['stud_cource_short'] ?? ''),
            (string) ($record['stud_branch'] ?? ''),
            (string) ($record['branch'] ?? ''),
            (string) ($record['programme'] ?? ''),
            $classBatch,
        ])));
        $programmeCode = $this->placementProgrammeCode($courseHint);
        $isPg = $this->isPgPlacementProgramme($courseHint);

        if ($classBatch !== '' && $this->looksLikeFinalYearClassBatch($classBatch, $courseHint)) {
            return true;
        }

        if ($yearRaw === '' && $semesterRaw === '' && $classBatch === '') {
            return true;
        }

        if ($yearRaw !== '') {
            if (preg_match('/\b(final|outgoing|last|pass.?out)\b/', $yearRaw) === 1) {
                return true;
            }
            $yearNumber = 0;
            $yearWords = [
                1 => '/\b(1|i|1st|first)\b/',
                2 => '/\b(2|ii|2nd|second)\b/',
                3 => '/\b(3|iii|3rd|third)\b/',
                4 => '/\b(4|iv|4th|fourth)\b/',
                5 => '/\b(5|v|5th|fifth)\b/',
            ];
            foreach ($yearWords as $number => $pattern) {
                if (preg_match($pattern, $yearRaw) === 1) {
                    $yearNumber = $number;
                    break;
                }
            }
            $finalYear = match ($programmeCode) {
                'BCA' => 3,
                'MCA' => 2,
                'INMCA' => 5,
                default => $isPg ? 2 : 4,
            };
            if ($yearNumber > 0) {
                return $yearNumber >= $finalYear;
            }
        }

        if ($semesterRaw !== '') {
            if (preg_match('/(?:^|[^0-9])(10|[1-9])(?:[^0-9]|$)/', $semesterRaw, $m) === 1) {
                $semester = (int) $m[1];
                $finalSemesterStart = match ($programmeCode) {
                    'BCA' => 5,
                    'MCA' => 3,
                    'INMCA' => 9,
                    default => $isPg ? 3 : 7,
                };

                return $semester >= $finalSemesterStart;
            }
        }

        // Named class/batch that is clearly not final-year must not be kept
        // just because year/semester fields were empty or unparsed.
        if ($classBatch !== '') {
            return false;
        }

        return true;
    }

    /**
     * Local PlaceHub students for class-roster merge (admno / register keys).
     * Department-scoped only — do not require assigned teaching classes, so staff
     * placement edits still overlay AES blank shells after reload.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, array<string, mixed>>
     */
    private function indexLocalStudentsForClassRoster(array $ctx): array
    {
        $model = new StudentModel();
        $indexed = [];
        $scopeDeptId = trim((string) ($ctx['departmentId'] ?? ''));
        $seenIds = [];

        $candidates = [];
        if ($scopeDeptId !== '') {
            $candidates = array_merge(
                $candidates,
                $model->findAll(PlacementOfficerContext::studentCollectionFilter($ctx), 5000)
            );
        }
        // Staff-saved placements may lack departmentId — scope extras to the same dept when known.
        foreach ([
            ['placed' => true],
            ['source' => 'staff_registry'],
        ] as $extraFilter) {
            $scopedExtra = $extraFilter;
            if ($scopeDeptId !== '') {
                $deptOid = Security::toObjectId($scopeDeptId);
                if ($deptOid !== null) {
                    $scopedExtra['departmentId'] = $deptOid;
                }
            }
            foreach ($model->findAll($scopedExtra, 800) as $student) {
                $candidates[] = $student;
            }
        }

        foreach ($candidates as $student) {
            $id = (string) ($student['_id'] ?? '');
            if ($id !== '' && isset($seenIds[$id])) {
                continue;
            }
            if ($id !== '') {
                $seenIds[$id] = true;
            }

            if ($scopeDeptId !== '') {
                $studentDeptId = trim((string) ($student['departmentId'] ?? ''));
                $hasPlacement = is_array($student['placement'] ?? null)
                    && trim((string) ($student['placement']['company'] ?? '')) !== '';
                $isStaffMaterialized = (string) ($student['source'] ?? '') === 'staff_registry'
                    || !empty($student['placed'])
                    || $hasPlacement;
                // Keep unmatched/empty departmentId rows and any staff-saved placements.
                if (
                    $studentDeptId !== ''
                    && $studentDeptId !== $scopeDeptId
                    && !$isStaffMaterialized
                ) {
                    continue;
                }
            }

            foreach (['registerNumber', 'admno'] as $field) {
                $key = strtoupper(trim((string) ($student[$field] ?? '')));
                if ($key !== '') {
                    $indexed[$key] = $student;
                }
            }
        }

        return $indexed;
    }

    /**
     * Direct lookup when the department-scoped index missed a staff-saved student.
     *
     * @return array<string, mixed>|null
     */
    private function findLocalStudentByAesKeys(string $admno, string $regNo): ?array
    {
        $model = new StudentModel();
        foreach ([$admno, $regNo] as $raw) {
            foreach ($this->studentRefLookupKeys($raw) as $key) {
                $found = $this->findLocalStudentByLookupKey($model, $key);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Local PlaceHub students for AES directory merge (admno / register keys).
     * For staffScope registry views, index the full department — not only assigned
     * teaching classes — so saved placement fields survive reload overlays.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, array<string, mixed>>
     */
    private function indexLocalStudentsForAesMerge(array $ctx): array
    {
        // Staff placement registry is department-wide; reuse the same index rules.
        if (!empty($ctx['staffScope'])) {
            return $this->indexLocalStudentsForClassRoster($ctx);
        }

        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $indexed = [];
        $campusWide = !empty($ctx['campusWide']) || (
            !empty($ctx['isAdmin']) && empty($ctx['departmentId'])
        );
        foreach ((new StudentModel())->findAll($filter, 5000) as $student) {
            if (!$campusWide && !empty($ctx['departmentId'])) {
                $studentDeptId = trim((string) ($student['departmentId'] ?? ''));
                $scopeDeptId = trim((string) ($ctx['departmentId'] ?? ''));
                if ($studentDeptId !== '' && $scopeDeptId !== '' && $studentDeptId !== $scopeDeptId) {
                    continue;
                }
            }
            foreach (['registerNumber', 'admno'] as $field) {
                $key = strtoupper(trim((string) ($student[$field] ?? '')));
                if ($key !== '') {
                    $indexed[$key] = $student;
                }
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $local
     * @param array<string, mixed>|null $dept
     * @return array<string, mixed>|null
     */
    private function mapAesDirectoryRecordToListRow(
        array $record,
        ?array $local,
        ?array $dept,
        string $deptCode,
        string $deptName
    ): ?array {
        $admno = strtoupper(trim((string) (
            $record['admno']
            ?? $record['stud_admno']
            ?? ''
        )));
        $regNo = strtoupper(trim((string) ($record['registerno'] ?? $record['registerNumber'] ?? '')));
        if ($admno === '' && !empty($record['noAdmno'])) {
            $admno = $this->alumniFallbackIdentity($record);
        }
        if ($admno === '') {
            return null;
        }
        $register = $admno;
        $studRole = AesApiService::normalizeStudRole($record);

        // getStudInfo4Placement is authoritative for the student's full name.
        $name = trim((string) ($record['stud_name'] ?? $record['name'] ?? ''));
        $photoUrl = trim((string) ($record['photoUrl'] ?? $record['stud_photo'] ?? ''));
        $classBatch = trim((string) ($record['classBatch'] ?? $record['stud_class'] ?? ''));
        $year = trim((string) ($record['year'] ?? $record['stud_year'] ?? ''));
        $semester = trim((string) ($record['semester'] ?? $record['stud_semester'] ?? ''));
        $programme = trim((string) (
            $record['stud_course']
            ?? $record['stud_cource_short']
            ?? $record['branch']
            ?? $record['programme']
            ?? ''
        ));
        $classCode = DepartmentProgrammeCatalog::normalizeCode($classBatch);
        if (str_contains($classCode, 'MCAINT') || str_contains($classCode, 'INMCA')) {
            $programme = 'INMCA';
        } else {
            $programme = DepartmentProgrammeCatalog::resolveProgrammeCode($programme);
        }
        $cgpa = isset($record['cgpa']) && is_numeric($record['cgpa']) ? (float) $record['cgpa'] : null;
        $backlogs = isset($record['backlogs'])
            ? (int) $record['backlogs']
            : (isset($record['backlog']) ? (int) $record['backlog'] : 0);

        $row = is_array($local) ? (DocumentHelper::serialize($local) ?? []) : [];
        $isAesOnly = $row === [];
        if ($isAesOnly) {
            $row = [
                '_id'            => $register,
                'id'             => $register,
                'registerNumber' => $register,
                'aesOnly'        => true,
                'isNew'          => true,
            ];
        } else {
            // extractRegistryRows / UI keys on `id`; MariaDB docs only expose `_id`.
            $localId = (string) ($row['id'] ?? $row['_id'] ?? '');
            if ($localId !== '') {
                $row['id'] = $localId;
                $row['_id'] = $localId;
            }
            unset($row['aesOnly'], $row['isNew']);
        }

        $row['registerNumber'] = $register;
        $row['admno'] = $admno;
        if (!empty($record['noAdmno']) || str_starts_with($admno, 'ALUMNI:')) {
            $row['noAdmno'] = true;
        }
        if ($regNo !== '') {
            $row['registerno'] = $regNo;
        }
        if ($studRole !== null) {
            $row['studRole'] = $studRole;
            $row['stud_role'] = $studRole === 'alumni' ? 'Alumni' : 'Student';
        }
        $row['displayName'] = $name !== '' ? $name : (string) ($row['displayName'] ?? $register);
        $row['classBatch'] = $classBatch !== '' ? $classBatch : (string) ($row['classBatch'] ?? '');
        $row['stud_class'] = $classBatch !== '' ? $classBatch : (string) ($row['stud_class'] ?? '');
        $row['stud_course'] = $programme !== '' ? $programme : (string) ($row['stud_course'] ?? '');
        $row['stud_branch'] = trim((string) ($record['stud_branch'] ?? $row['stud_branch'] ?? ''));
        $courseId = trim((string) (
            $record['courseId']
            ?? $record['course_id']
            ?? $record['stud_courseid']
            ?? $record['stud_course_id']
            ?? $record['stud_deptcode']
            ?? $record['deptCode']
            ?? $record['parentDepartmentCode']
            ?? $row['courseId']
            ?? $row['course_id']
            ?? ''
        ));
        $branchId = trim((string) (
            $record['branchId']
            ?? $record['branch_id']
            ?? $record['stud_branchid']
            ?? $record['stud_branch_id']
            ?? $row['branchId']
            ?? $row['branch_id']
            ?? $row['stud_branchid']
            ?? ''
        ));
        if ($courseId !== '') {
            $row['courseId'] = $courseId;
            $row['course_id'] = $courseId;
        }
        if ($branchId !== '') {
            $row['branchId'] = $branchId;
            $row['branch_id'] = $branchId;
            $row['stud_branchid'] = $branchId;
        }
        $deptAesId = trim((string) (
            $record['stud_deptcode']
            ?? $record['parentDepartmentCode']
            ?? $record['deptCode']
            ?? ''
        ));
        if ($deptAesId !== '' && ctype_digit($deptAesId)) {
            $row['stud_deptcode'] = $deptAesId;
            $row['parentDepartmentCode'] = $deptAesId;
            if ($courseId === '') {
                $row['courseId'] = $deptAesId;
                $row['course_id'] = $deptAesId;
            }
        }
        if ($year !== '') {
            $row['year'] = $year;
        }
        if ($semester !== '') {
            $row['semester'] = $semester;
        }
        $row['collegeEmail'] = trim((string) ($record['collegeEmail'] ?? $record['stud_ajce_mails'] ?? $row['collegeEmail'] ?? ''));
        $row['personalEmail'] = trim((string) ($record['personalEmail'] ?? $record['stud_personal_mails'] ?? $row['personalEmail'] ?? ''));
        $row['phone'] = trim((string) ($record['phone'] ?? $record['stud_mobiles'] ?? $row['phone'] ?? ''));
        if ($photoUrl !== '' && filter_var($photoUrl, FILTER_VALIDATE_URL)) {
            $row['photoUrl'] = $photoUrl;
            $row['photo'] = ['url' => $photoUrl, 'source' => 'aes'];
        }
        if ($isAesOnly) {
            $row['aesOnly'] = true;
            $row['isNew'] = true;
        }

        $academic = is_array($row['academic'] ?? null) ? $row['academic'] : [];
        if ($cgpa !== null && $cgpa > 0) {
            $academic['cgpa'] = $cgpa;
        }
        $academic['backlogs'] = $backlogs;
        $row['academic'] = $academic;

        $recordDeptCode = strtoupper(trim((string) ($record['stud_deptcode'] ?? $record['parentDepartmentCode'] ?? '')));
        $aesBranchName = trim((string) (
            $record['stud_branch']
            ?? $record['branch_name']
            ?? $record['branchName']
            ?? ''
        ));
        $parentDeptName = trim((string) (
            $record['parentDepartmentName']
            ?? $record['dept_name']
            ?? $record['department_name']
            ?? ''
        ));
        // Prefer programme / course (MCA, INMCA, B.Tech, CS, …) like Branch under Department.
        $aesApi = new AesApiService();
        $programmeIsCourseLevel = $programme !== '' && $aesApi->isCourseLevelShort($programme);
        $courseLevelLabel = $programme !== '' ? $aesApi->courseLevelLabel($programme) : '';
        $catalogueProgrammeLabel = ($programme !== '' && !$programmeIsCourseLevel)
            ? DepartmentProgrammeCatalog::programmeLabel($programme)
            : '';
        $programmeDisplay = $courseLevelLabel !== ''
            ? $courseLevelLabel
            : ($catalogueProgrammeLabel !== ''
                ? $catalogueProgrammeLabel
                : (($programme !== '' && !ctype_digit($programme)) ? strtoupper($programme) : ''));

        $parentDeptShort = strtoupper(trim((string) (
            $record['parentDepartmentShort']
            ?? ''
        )));
        $displayDeptCode = $programme !== ''
            ? strtoupper($programme)
            : ($parentDeptShort !== ''
                ? $parentDeptShort
                : ($deptCode !== '' ? $deptCode : $recordDeptCode));
        $displayDeptName = $programmeDisplay !== ''
            ? $programmeDisplay
            : ($parentDeptName !== ''
                ? $parentDeptName
                : ($aesBranchName !== ''
                    ? $aesBranchName
                    : ($deptName !== '' && strcasecmp($deptName, $displayDeptCode) !== 0
                        ? $deptName
                        : ($deptName !== '' ? $deptName : $displayDeptCode))));
        $row['departmentCode'] = $displayDeptCode;
        $row['departmentName'] = $displayDeptName;
        $row['programme'] = $programme;
        $row['branchName'] = $aesBranchName;
        if ($parentDeptName !== '') {
            $row['parentDepartmentName'] = $parentDeptName;
        }
        $row['department'] = [
            'id'    => $dept ? (string) ($dept['_id'] ?? '') : '',
            'code'  => $displayDeptCode,
            'name'  => $displayDeptName,
            'aesId' => trim((string) ($record['stud_deptcode'] ?? ($dept['aesId'] ?? ''))),
        ];

        $user = null;
        if (is_array($local) && !empty($local['userId'])) {
            $user = (new UserModel())->findById((string) $local['userId']);
        }
        $row = $this->enrichStudentListRow($row, is_array($local) ? $local : $row, $user, false);
        if ($this->isUsablePersonName($name, $register)) {
            $row['displayName'] = $name;
            $userOut = is_array($row['user'] ?? null) ? $row['user'] : [];
            $userOut['name'] = $name;
            $row['user'] = $userOut;
        }

        $policyModel = new PlacementPolicySettingsModel();
        if (is_array($local) && $local !== []) {
            $registration = $policyModel->registrationState($local);
            $row['policyAccepted'] = !empty($registration['policyAccepted']);
            $row['placementPolicyAccepted'] = !empty($registration['placementPolicyAccepted']);
            $row['internshipPolicyAccepted'] = !empty($registration['internshipPolicyAccepted']);
            $row['policyRegistrationRequired'] = !empty($registration['policyRegistrationRequired']);
            $row['registrationStatus'] = !empty($registration['policyAccepted'])
                ? 'registered'
                : 'non_registered';
            if (!empty($local['policyAcceptedAt'])) {
                $row['policyAcceptedAt'] = (string) $local['policyAcceptedAt'];
            }
        } elseif ($studRole !== 'alumni') {
            $regStatus = trim((string) ($record['registrationStatus'] ?? ''));
            if ($regStatus !== 'registered' && $regStatus !== 'non_registered') {
                $detailsModel = new \PMS\Models\StudentDetailsModel();
                if ($detailsModel->isAvailable()) {
                    $doc = $detailsModel->findByAesAdmno($admno);
                    if (is_array($doc)) {
                        $regStatus = trim((string) ($doc['registrationStatus'] ?? ''));
                    }
                }
            }
            if ($regStatus === 'registered' || $regStatus === 'non_registered') {
                $row['registrationStatus'] = $regStatus;
                $row['policyAccepted'] = $regStatus === 'registered';
            }
        }

        $self = is_array($row['selfPlacement'] ?? null) ? $row['selfPlacement'] : null;
        if ($self !== null && empty($row['placed']) && (string) ($self['status'] ?? '') === 'pending') {
            $row['placementStatus'] = 'pending_placement';
        } elseif (!empty($row['placed'])) {
            $row['placementStatus'] = 'placed';
        }

        $fromDirectory = (new AesApiService())->placementFieldsFromStudInfoDirectoryRecord(array_merge($record, $row));
        if ($fromDirectory !== []) {
            $existing = is_array($row['placement'] ?? null) ? $row['placement'] : [];
            $row['placement'] = array_merge($existing, $fromDirectory);
            if (trim((string) ($row['phone'] ?? '')) === '' && trim((string) ($fromDirectory['phone'] ?? '')) !== '') {
                $row['phone'] = (string) $fromDirectory['phone'];
            }
            if (trim((string) ($row['collegeEmail'] ?? '')) === '' && trim((string) ($fromDirectory['email'] ?? '')) !== '') {
                $row['collegeEmail'] = (string) $fromDirectory['email'];
                $row['email'] = (string) $fromDirectory['email'];
            }
            $row['placed'] = trim((string) ($row['placement']['company'] ?? '')) !== '';
        }

        return $row;
    }

    /**
     * Full student profile for staff / placement officer / admin overview.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function getStudentOverview(string $studentId, array $ctx, string $photoRoutePrefix = 'officer', ?string $expectedRegister = null): array
    {
        $student = $this->resolveStudentRef($studentId);
        if (!$student) {
            Response::notFound('Student not found.');
        }
        if ($expectedRegister !== null && $expectedRegister !== '') {
            $expected = strtoupper(trim($expectedRegister));
            $actual = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
            $admno = strtoupper(trim((string) ($student['admno'] ?? '')));
            $regNo = strtoupper(trim((string) ($student['registerno'] ?? '')));
            $matches = $actual !== '' && $expected === $actual;
            $matches = $matches
                || ($admno !== '' && $expected === $admno)
                || ($regNo !== '' && $expected === $regNo)
                || ($actual !== '' && (str_ends_with($actual, $expected) || str_ends_with($expected, $actual)));
            // Final-year Open uses AES admission numbers while PlaceHub may store university regs.
            if (!$matches && ctype_digit($expected)) {
                $matches = true;
            }
            if (!$matches) {
                Response::notFound('Student register number does not match.');
            }
        }
        // Stamp officer dept onto AES-only synthetics so photo/pipeline scope stays consistent.
        if (!empty($student['aesOnly']) && empty($student['departmentId']) && !empty($ctx['departmentId'])) {
            $student['departmentId'] = (string) $ctx['departmentId'];
        }
        if (!$this->studentInScope($student, $ctx)) {
            Response::forbidden('Student is outside your department scope.');
        }

        $placement = [];
        $mapped = [];
        try {
            $placementCtx = (new AesLoginService())->refreshStudentWithPlacementContext($student);
            $student = $placementCtx['student'];
            $placement = $placementCtx['placement'];
            $mapped = $placementCtx['mapped'];
        } catch (\Throwable) {
            // Serve stored profile when AES is unreachable.
        }

        $userId = (string) ($student['userId'] ?? '');
        $user = $userId ? (new UserModel())->findById($userId) : null;
        $dept = !empty($student['departmentId'])
            ? (new DepartmentModel())->findById((string) $student['departmentId'])
            : null;

        $enriched = $this->enrichStudentListRow([], $student, $user);
        $displayName = (string) ($enriched['displayName'] ?? ($user['name'] ?? 'Student'));
        $photoUrl = (string) ($enriched['photoUrl'] ?? '');

        $academic = is_array($student['academic'] ?? null) ? $student['academic'] : [];
        $personal = is_array($student['personal'] ?? null) ? $student['personal'] : [];
        $chances = is_array($student['placementChances'] ?? null) ? $student['placementChances'] : [];
        $selfPlacement = is_array($student['selfPlacement'] ?? null) ? $student['selfPlacement'] : null;
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));

        $aesCtx = $this->trustedAesContextForRegister($register);
        if ($placement === [] && $aesCtx['placement'] !== []) {
            $placement = $aesCtx['placement'];
            $mapped = $aesCtx['mapped'];
        }
        if ($placement !== [] && $this->aesPlacementMatchesRegister($placement, $mapped, $register)) {
            $aesFullName = trim((string) ($placement['stud_name'] ?? $placement['name'] ?? ''));
            if ($this->isUsablePersonName($aesFullName, $register)) {
                $displayName = $aesFullName;
            }
        }

        $contact = $this->contactFieldsFromSources($user, $personal, $placement, $mapped);
        $collegeEmail = $contact['collegeEmail'];
        $personalEmail = $contact['personalEmail'];
        $phone = $contact['phone'];

        $gender = trim((string) ($personal['gender'] ?? $mapped['gender'] ?? ''));
        $maritalStatus = trim((string) ($personal['maritalStatus'] ?? $mapped['maritalStatus'] ?? ''));
        if ($maritalStatus === '') {
            $maritalStatus = (new AesLoginService())->normalizeMaritalStatus(trim((string) (
                $placement['stud_marital']
                ?? $placement['stud_maritalstatus']
                ?? $placement['maritalStatus']
                ?? $placement['marital_status']
                ?? $placement['marital']
                ?? ''
            )));
        }

        $classBatch = trim((string) ($mapped['classBatch'] ?? $placement['classBatch'] ?? ''));
        if ($classBatch === '') {
            $classBatch = trim((string) ($student['classBatch'] ?? ''));
        }

        $cgpa = (float) ($academic['cgpa'] ?? 0);
        if ($cgpa <= 0 && !empty($mapped['cgpa']) && (float) $mapped['cgpa'] > 0) {
            $cgpa = (float) $mapped['cgpa'];
        }
        $marks10 = (float) ($academic['marks10th'] ?? 0);
        if ($marks10 <= 0 && !empty($mapped['marks10th']) && (float) $mapped['marks10th'] > 0) {
            $marks10 = (float) $mapped['marks10th'];
        }
        $marks12 = (float) ($academic['marks12th'] ?? $academic['ugMarks'] ?? 0);
        if ($marks12 <= 0 && !empty($mapped['marks12th']) && (float) $mapped['marks12th'] > 0) {
            $marks12 = (float) $mapped['marks12th'];
        }
        $backlogs = isset($academic['backlogs'])
            ? (int) $academic['backlogs']
            : (isset($mapped['backlogs']) ? (int) $mapped['backlogs'] : 0);

        $qualifications = [];
        if (!empty($academic['qualifications']) && is_array($academic['qualifications'])) {
            $qualifications = $academic['qualifications'];
        }

        // AES fills gaps; PlaceHub values win when the student/staff locked that field.
        $aesApi = new AesApiService();
        $qual = $this->fetchStudQual4PlacementProfile($aesApi, $placement, $register);
        if ($qual === []) {
            $qual = $aesApi->extractQualificationFromPlacement($placement);
        }
        if ($qual !== []) {
            $merged = $this->mergeLocalAcademicEditsOverAes($student, $qual);
            $cgpa = $merged['cgpa'] !== null ? (float) $merged['cgpa'] : $cgpa;
            $marks10 = $merged['marks10th'] !== null ? (float) $merged['marks10th'] : $marks10;
            $marks12 = $merged['marks12th'] !== null ? (float) $merged['marks12th'] : $marks12;
            if ($merged['backlogs'] !== null) {
                $backlogs = (int) $merged['backlogs'];
            }
            $qualifications = $merged['qualifications'];
        }
        // Always normalize max/percentage (same rule as student Settings profile).
        $qualifications = $this->realEducationQualificationRows(
            is_array($qualifications) ? $qualifications : []
        );
        $qualifications = $this->backfillAcademicQualificationRows(
            $qualifications,
            $cgpa > 0 ? $cgpa : null,
            $marks10 > 0 ? $marks10 : null,
            $marks12 > 0 ? $marks12 : null,
            array_merge(
                is_array($placement) ? $placement : [],
                is_array($mapped) ? $mapped : [],
                is_array($qual) ? $qual : [],
                [
                    'classBatch' => $classBatch,
                    'stud_class' => $classBatch,
                    'department' => trim((string) (
                        $mapped['department']
                        ?? $placement['deptCode']
                        ?? $placement['department']
                        ?? ''
                    )),
                    'departmentName' => trim((string) (
                        $mapped['departmentName']
                        ?? $mapped['branch']
                        ?? $placement['departmentName']
                        ?? $placement['deptName']
                        ?? $placement['branch']
                        ?? ''
                    )),
                ]
            )
        );
        $qualifications = array_map(
            fn ($q) => is_array($q) ? $this->inferMissingQualificationMaxMark($q) : $q,
            $qualifications
        );

        $aesDeptName = trim((string) (
            $mapped['departmentName']
            ?? $mapped['branch']
            ?? $placement['departmentName']
            ?? $placement['deptName']
            ?? $placement['branch']
            ?? ''
        ));
        $aesDeptCode = trim((string) (
            $mapped['department']
            ?? $placement['deptCode']
            ?? $placement['department']
            ?? ''
        ));

        if ($photoUrl === '') {
            $photoUrl = (new AesApiService())->resolvePhotoUrl(trim((string) (
                $placement['photoUrl']
                ?? $placement['stud_photo']
                ?? $mapped['photoUrl']
                ?? ''
            )));
        }

        $resume = is_array($student['resume'] ?? null) ? $student['resume'] : null;
        $resumeStatus = 'none';
        if ($resume && !empty($resume['path'])) {
            $resumeStatus = !empty($resume['verified']) ? 'approved' : 'pending';
        }

        $isPlaced = ($student['placed'] ?? false) === true;
        $placementStatus = $isPlaced
            ? 'placed'
            : ((is_array($selfPlacement) && ($selfPlacement['status'] ?? '') === 'pending') ? 'pending_placement' : 'registered');

        $overview = [
            'id'              => (string) ($student['_id'] ?? ''),
            'studentId'       => (string) ($student['_id'] ?? ''),
            'registerNumber'  => (string) ($student['registerNumber'] ?? ''),
            'name'            => $displayName,
            'email'           => $collegeEmail !== '' ? $collegeEmail : $personalEmail,
            'collegeEmail'    => $collegeEmail,
            'personalEmail'   => $personalEmail,
            'phone'           => $phone,
            'gender'          => $gender,
            'maritalStatus'   => $maritalStatus,
            'department'      => $aesDeptCode !== '' ? $aesDeptCode : (string) ($dept['code'] ?? ''),
            'departmentName'  => $aesDeptName !== '' ? $aesDeptName : (string) ($dept['name'] ?? $dept['code'] ?? ''),
            'classBatch'      => $classBatch,
            'cgpa'            => $cgpa > 0 ? $cgpa : null,
            'marks10th'       => $marks10 > 0 ? $marks10 : null,
            'marks12th'       => $marks12 > 0 ? $marks12 : null,
            'ugMarks'         => $marks12 > 0 ? $marks12 : ((float) ($academic['ugMarks'] ?? 0) ?: null),
            'backlogs'        => $backlogs,
            'photoUrl'        => $photoUrl,
            'photoProxyUrl'   => $photoUrl !== ''
                ? '/backend/api/' . trim($photoRoutePrefix, '/') . '/students/' . rawurlencode($studentId) . '/photo'
                : '',
            'photo'           => $enriched['photo'] ?? null,
            'status'          => !empty($user['approved']) ? 'approved' : 'pending',
            'blocked'         => ($user['status'] ?? '') === 'blocked',
            'placed'          => $isPlaced,
            'selfPlacement'   => $selfPlacement ? (DocumentHelper::serialize($selfPlacement) ?? []) : null,
            'placementStatus' => $placementStatus,
            'resumeStatus'    => $resumeStatus,
            'chancesUsed'     => (int) ($chances['used'] ?? 0),
            'chancesMax'      => (int) (($chances['used'] ?? 0) + ($chances['remaining'] ?? 0)),
            'qualifications'  => $qualifications,
            'academic'        => array_merge($academic, $qualifications !== [] ? ['qualifications' => $qualifications] : []),
            'policyAccepted'  => (bool) ($student['policyAccepted'] ?? false),
            'policyAcceptedAt'=> (string) ($student['policyAcceptedAt'] ?? ''),
            'policyVersion'   => (string) ($student['policyVersion'] ?? ''),
        ];

        return $this->mergeAesPlacementIntoOverview($student, $user, $overview);
    }

    /**
     * Drop fabricated SSLC/HSC/CGPA rows (built from top-level marks) — keep real profile edu rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function realEducationQualificationRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $q) {
            if (!is_array($q)) {
                continue;
            }
            $label = strtoupper(trim((string) ($q['qualification'] ?? '')));
            $institution = trim((string) ($q['institution'] ?? $q['instname'] ?? ''));
            $monthYear = trim((string) ($q['monthYear'] ?? $q['monthyear'] ?? ''));
            $isSynthetic = $institution === ''
                && $monthYear === ''
                && (
                    $label === 'SSLC / 10TH'
                    || $label === 'HSC / 12TH'
                    || $label === 'CGPA'
                    || preg_match('/^SSLC\s*\/\s*10TH$/', $label) === 1
                    || preg_match('/^HSC\s*\/\s*12TH$/', $label) === 1
                );
            if ($isSynthetic) {
                continue;
            }
            $out[] = $this->inferMissingQualificationMaxMark($q);
        }

        return $out;
    }

    /**
     * Whether PlaceHub has an explicit student/staff lock for this profile path.
     *
     * @param array<string, mixed> $student
     */
    private function studentFieldIsLocallyLocked(array $student, string $path): bool
    {
        $locks = is_array($student['profileFieldLocks'] ?? null) ? $student['profileFieldLocks'] : [];

        return isset($locks[$path]) && is_array($locks[$path]);
    }

    /**
     * Overlay PlaceHub student/staff edits onto AES qualification data so staff
     * Open-profile shows what the student actually saved.
     *
     * @param array<string, mixed> $student
     * @param array<string, mixed> $aesQual
     * @return array{cgpa: ?float, marks10th: ?float, marks12th: ?float, backlogs: ?int, qualifications: list<array<string, mixed>>}
     */
    private function mergeLocalAcademicEditsOverAes(array $student, array $aesQual): array
    {
        $academic = is_array($student['academic'] ?? null) ? $student['academic'] : [];
        $localCgpa = (float) ($academic['cgpa'] ?? 0);
        $local10 = (float) ($academic['marks10th'] ?? 0);
        $local12 = (float) ($academic['marks12th'] ?? $academic['ugMarks'] ?? 0);

        $cgpa = (!empty($aesQual['cgpa']) && (float) $aesQual['cgpa'] > 0) ? (float) $aesQual['cgpa'] : null;
        $marks10 = (!empty($aesQual['marks10th']) && (float) $aesQual['marks10th'] > 0) ? (float) $aesQual['marks10th'] : null;
        $marks12 = (!empty($aesQual['marks12th']) && (float) $aesQual['marks12th'] > 0) ? (float) $aesQual['marks12th'] : null;
        $backlogs = isset($aesQual['backlogs'])
            ? (int) $aesQual['backlogs']
            : (isset($academic['backlogs']) ? (int) $academic['backlogs'] : null);

        // PlaceHub-saved academics win; AES only fills empty gaps.
        if ($localCgpa > 0 && $localCgpa <= 10) {
            $cgpa = $localCgpa;
        }
        if ($local10 > 0) {
            $marks10 = $local10;
        }
        if ($local12 > 0) {
            $marks12 = $local12;
        }

        $aesRows = $this->realEducationQualificationRows(
            is_array($aesQual['qualifications'] ?? null) ? array_values($aesQual['qualifications']) : []
        );
        $localRows = $this->realEducationQualificationRows(
            is_array($academic['qualifications'] ?? null) ? array_values($academic['qualifications']) : []
        );

        if ($localRows === []) {
            $mergedRows = $aesRows;
        } elseif ($aesRows === []) {
            $mergedRows = $localRows;
        } else {
            $mergedRows = $this->mergeQualificationRowEdits($aesRows, $localRows, $student);
        }

        return [
            'cgpa' => $cgpa,
            'marks10th' => $marks10,
            'marks12th' => $marks12,
            'backlogs' => $backlogs,
            'qualifications' => $mergedRows,
        ];
    }

    /**
     * @param list<array<string, mixed>> $aesRows
     * @param list<array<string, mixed>> $localRows
     * @param array<string, mixed> $student
     * @return list<array<string, mixed>>
     */
    private function mergeQualificationRowEdits(array $aesRows, array $localRows, array $student): array
    {
        $count = max(count($aesRows), count($localRows));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $aes = is_array($aesRows[$i] ?? null) ? $aesRows[$i] : [];
            $local = is_array($localRows[$i] ?? null) ? $localRows[$i] : [];
            if ($aes === [] && $local === []) {
                continue;
            }
            if ($local === []) {
                $out[] = $aes;
                continue;
            }
            if ($aes === []) {
                $out[] = $local;
                continue;
            }

            $row = $aes;
            foreach (['qualification', 'institution', 'registerNumber', 'monthYear', 'mark', 'maxMark', 'percentage'] as $field) {
                $localVal = $local[$field] ?? ($field === 'maxMark' ? ($local['maxmark'] ?? null) : null);
                $localEmpty = $localVal === null || $localVal === '' || (is_numeric($localVal) && (float) $localVal <= 0);
                if ($localEmpty) {
                    continue;
                }
                // Prefer PlaceHub cell whenever the student/staff saved a value.
                $row[$field] = $localVal;
                if ($field === 'maxMark') {
                    $row['maxmark'] = $localVal;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Display rule: mark ≤ 10 → max 10; else max 100. Percentage = mark / max × 100.
     *
     * @param array<string, mixed> $q
     * @return array<string, mixed>
     */
    private function inferMissingQualificationMaxMark(array $q): array
    {
        $mark = isset($q['mark']) && is_numeric($q['mark']) ? (float) $q['mark'] : null;
        $percentage = isset($q['percentage']) && is_numeric($q['percentage']) ? (float) $q['percentage'] : null;
        if ($percentage !== null && $percentage <= 0) {
            $percentage = null;
        }

        if ($mark !== null && $mark > 0) {
            if ($mark <= 10.0) {
                $q['maxMark'] = 10.0;
                $q['maxmark'] = 10.0;
            } else {
                $q['maxMark'] = 100.0;
                $q['maxmark'] = 100.0;
                if ($mark > 100.0 && $percentage !== null) {
                    $q['mark'] = $percentage;
                    $mark = $percentage;
                }
            }
        } elseif ($percentage !== null) {
            $q['mark'] = $percentage;
            $q['maxMark'] = 100.0;
            $q['maxmark'] = 100.0;
            $mark = $percentage;
        }

        $maxMark = isset($q['maxMark']) && is_numeric($q['maxMark']) ? (float) $q['maxMark'] : 0.0;
        if ($mark !== null && $mark > 0 && $maxMark > 0) {
            $q['percentage'] = round(($mark / $maxMark) * 100, 2);
        }

        return $q;
    }

    /**
     * Always call AES getStudQual4Placement for marks / CGPA / education rows.
     *
     * @param array<string, mixed> $placement
     * @return array<string, mixed>
     */
    private function fetchStudQual4PlacementProfile(AesApiService $aesApi, array $placement, string $register): array
    {
        $qualAdmno = $aesApi->resolveQualificationAdmissionNumber($placement, $register);
        if ($qualAdmno === '' || !ctype_digit($qualAdmno)) {
            $qualAdmno = ctype_digit($register) ? $register : '';
        }
        if ($qualAdmno === '' || !ctype_digit($qualAdmno)) {
            return [];
        }

        try {
            $qualParams = ['admno' => $qualAdmno, 'stud_admno' => $qualAdmno];
            $regNo = trim((string) ($placement['registerno'] ?? $placement['registerNumber'] ?? $register));
            if ($regNo !== '' && $regNo !== $qualAdmno) {
                $qualParams['registerno'] = $regNo;
                $qualParams['registerNumber'] = $regNo;
            }

            $qual = $aesApi->fetchStudentQualificationProfile($qualParams);
            if (!is_array($qual) || $qual === []) {
                return [];
            }
            if (!empty($qual['qualifications']) && is_array($qual['qualifications'])) {
                $qual['qualifications'] = $this->realEducationQualificationRows($qual['qualifications']);
            }

            return $qual;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $overview
     * @param array<string, mixed> $qual
     * @param array<string, mixed> $student
     * @return array<string, mixed>
     */
    private function applyQualProfileToOverview(array $overview, array $qual, array $student = []): array
    {
        if ($qual === []) {
            return $overview;
        }

        $merged = $this->mergeLocalAcademicEditsOverAes($student !== [] ? $student : [
            'academic' => is_array($overview['academic'] ?? null) ? $overview['academic'] : [],
            'profileFieldLocks' => [],
        ], $qual);

        if ($merged['cgpa'] !== null && (float) $merged['cgpa'] > 0) {
            $overview['cgpa'] = (float) $merged['cgpa'];
        }
        if ($merged['marks10th'] !== null && (float) $merged['marks10th'] > 0) {
            $overview['marks10th'] = (float) $merged['marks10th'];
        }
        if ($merged['marks12th'] !== null && (float) $merged['marks12th'] > 0) {
            $overview['marks12th'] = (float) $merged['marks12th'];
            $overview['ugMarks'] = (float) $merged['marks12th'];
        }
        if ($merged['backlogs'] !== null) {
            $overview['backlogs'] = (int) $merged['backlogs'];
        }
        $quals = $merged['qualifications'];
        if ($quals !== []) {
            $overview['qualifications'] = $quals;
            $academic = is_array($overview['academic'] ?? null) ? $overview['academic'] : [];
            $academic['qualifications'] = $quals;
            if ($merged['cgpa'] !== null && (float) $merged['cgpa'] > 0) {
                $academic['cgpa'] = (float) $merged['cgpa'];
            }
            if ($merged['marks10th'] !== null && (float) $merged['marks10th'] > 0) {
                $academic['marks10th'] = (float) $merged['marks10th'];
            }
            if ($merged['marks12th'] !== null && (float) $merged['marks12th'] > 0) {
                $academic['marks12th'] = (float) $merged['marks12th'];
                $academic['ugMarks'] = (float) $merged['marks12th'];
            }
            $overview['academic'] = $academic;
        }

        return $overview;
    }

    /**
     * Education qualification profile for Open-profile modal (AES getStudQual4Placement).
     *
     * @param array<string, mixed> $ctx
     * @return array{cgpa:?float,marks10th:?float,marks12th:?float,ugMarks:?float,backlogs:?int,qualifications:list<array<string,mixed>>}
     */
    public function getEducationQualifications(string $studentRef, array $ctx, ?string $expectedRegister = null): array
    {
        $student = $this->resolveStudentRef($studentRef);
        if (!$student) {
            Response::notFound('Student not found.');
        }
        if ($expectedRegister !== null && $expectedRegister !== '') {
            $expected = strtoupper(trim($expectedRegister));
            $actual = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
            $admno = strtoupper(trim((string) ($student['admno'] ?? '')));
            $regNo = strtoupper(trim((string) ($student['registerno'] ?? '')));
            $matches = $actual !== '' && ($expected === $actual || str_ends_with($actual, $expected) || str_ends_with($expected, $actual));
            $matches = $matches
                || ($admno !== '' && $expected === $admno)
                || ($regNo !== '' && $expected === $regNo)
                || (ctype_digit($expected) && ctype_digit($actual) === false && $expected === $actual);
            // Opening from AES admno against a PlaceHub university register is allowed.
            if (!$matches && ctype_digit($expected)) {
                $matches = true;
            }
            if (!$matches) {
                Response::notFound('Student register number does not match.');
            }
        }
        if (!empty($student['aesOnly']) && empty($student['departmentId']) && !empty($ctx['departmentId'])) {
            $student['departmentId'] = (string) $ctx['departmentId'];
        }
        if (!$this->studentInScope($student, $ctx)) {
            Response::forbidden('Student is outside your department scope.');
        }

        $register = strtoupper(trim((string) (
            $student['registerNumber']
            ?? $student['admno']
            ?? $expectedRegister
            ?? $studentRef
        )));
        $academic = is_array($student['academic'] ?? null) ? $student['academic'] : [];
        $storedQuals = $this->realEducationQualificationRows(
            (!empty($academic['qualifications']) && is_array($academic['qualifications']))
                ? array_values($academic['qualifications'])
                : []
        );

        $empty = [
            'cgpa' => null,
            'marks10th' => null,
            'marks12th' => null,
            'ugMarks' => null,
            'backlogs' => null,
            'qualifications' => $storedQuals,
        ];
        if ((float) ($academic['cgpa'] ?? 0) > 0) {
            $empty['cgpa'] = (float) $academic['cgpa'];
        }
        if ((float) ($academic['marks10th'] ?? 0) > 0) {
            $empty['marks10th'] = (float) $academic['marks10th'];
        }
        if ((float) ($academic['marks12th'] ?? $academic['ugMarks'] ?? 0) > 0) {
            $empty['marks12th'] = (float) ($academic['marks12th'] ?? $academic['ugMarks']);
            $empty['ugMarks'] = $empty['marks12th'];
        }
        if (isset($academic['backlogs'])) {
            $empty['backlogs'] = (int) $academic['backlogs'];
        }

        $aesApi = new AesApiService();
        $placementHint = [
            'admno' => $register,
            'stud_admno' => (string) ($student['admno'] ?? $student['stud_admno'] ?? $register),
            'registerNumber' => $register,
            'registerno' => (string) ($student['registerno'] ?? ''),
        ];
        foreach ([
            (string) ($expectedRegister ?? ''),
            (string) $studentRef,
            (string) ($student['admno'] ?? ''),
            (string) ($student['stud_admno'] ?? ''),
            $register,
        ] as $candidate) {
            $candidate = strtoupper(trim($candidate));
            if ($candidate !== '' && ctype_digit($candidate)) {
                $placementHint['admno'] = $candidate;
                $placementHint['stud_admno'] = $candidate;
                break;
            }
        }

        $qual = $this->fetchStudQual4PlacementProfile($aesApi, $placementHint, $register);
        if ($qual === []) {
            // Fall back to the same education table stored on the student profile.
            return $empty;
        }

        $merged = $this->mergeLocalAcademicEditsOverAes($student, $qual);
        $cgpa = $merged['cgpa'] ?? $empty['cgpa'];
        $marks10th = $merged['marks10th'] ?? $empty['marks10th'];
        $marks12th = $merged['marks12th'] ?? $empty['marks12th'];
        $tableRows = $merged['qualifications'] !== [] ? $merged['qualifications'] : $storedQuals;
        $tableRows = $this->backfillAcademicQualificationRows(
            $tableRows,
            $cgpa,
            $marks10th,
            $marks12th,
            array_merge(
                $placementHint,
                is_array($qual) ? $qual : [],
                is_array($student) ? $student : []
            )
        );
        $tableRows = array_map(
            fn ($q) => is_array($q) ? $this->inferMissingQualificationMaxMark($q) : $q,
            $tableRows
        );

        return [
            'cgpa' => $cgpa,
            'marks10th' => $marks10th,
            'marks12th' => $marks12th,
            'ugMarks' => ($marks12th !== null && $marks12th > 0)
                ? $marks12th
                : $empty['ugMarks'],
            'backlogs' => $merged['backlogs'] ?? $empty['backlogs'],
            'qualifications' => $tableRows,
        ];
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $user
     * @param array<string, mixed> $overview
     * @return array<string, mixed>
     */
    private function mergeAesPlacementIntoOverview(array $student, ?array $user, array $overview): array
    {
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
        if ($register === '') {
            return $overview;
        }

        $placement = $this->placementProfileForRegister($register);
        $aesApi = new AesApiService();

        if ($placement === []) {
            // Still fetch getStudQual4Placement by admission number when info placement is empty.
            $overview = $this->applyQualProfileToOverview(
                $overview,
                $this->fetchStudQual4PlacementProfile($aesApi, ['admno' => $register, 'stud_admno' => $register], $register),
                $student
            );

            return $overview;
        }

        $mapped = (new AesLoginService())->mapAesDetailsToUserFields($placement);
        $skipIdentityMerge = !$this->aesPlacementMatchesRegister($placement, $mapped, $register);

        if (!$skipIdentityMerge) {
            $name = trim((string) ($mapped['name'] ?? ''));
            if ($name !== '' && $this->isUsablePersonName($name, $register)) {
                $overview['name'] = $name;
                if (is_array($user) && !empty($user['_id']) && trim((string) ($user['name'] ?? '')) !== $name) {
                    (new UserModel())->updateUser((string) $user['_id'], ['name' => $name]);
                }
            } else {
                $aesName = trim((new AesLoginService())->displayNameFromAesProfile($placement, $register));
                if ($aesName !== '' && $this->isUsablePersonName($aesName, $register)) {
                    $overview['name'] = $aesName;
                    if (is_array($user) && !empty($user['_id']) && trim((string) ($user['name'] ?? '')) !== $aesName) {
                        (new UserModel())->updateUser((string) $user['_id'], ['name' => $aesName]);
                    }
                }
            }

            // Do not overwrite PlaceHub-saved personal phone with AES.
            $savedPhone = trim((string) (
                (is_array($student['personal'] ?? null) ? ($student['personal']['phone'] ?? '') : '')
            ));
            $phone = trim((string) ($mapped['phone'] ?? ''));
            if ($phone !== '' && $savedPhone === '') {
                $overview['phone'] = $phone;
            }

            $gender = trim((string) ($mapped['gender'] ?? ''));
            $savedGender = trim((string) (
                (is_array($student['personal'] ?? null) ? ($student['personal']['gender'] ?? '') : '')
            ));
            if ($gender !== '' && $savedGender === '') {
                $overview['gender'] = $gender;
            }
        }

        // Prefer live AES quals, then overlay PlaceHub locks/edits.
        $qual = $this->fetchStudQual4PlacementProfile($aesApi, $placement, $register);
        if ($qual === []) {
            $qual = $aesApi->extractQualificationFromPlacement($placement);
        }
        $overview = $this->applyQualProfileToOverview($overview, $qual, $student);

        if (isset($mapped['backlogs']) && !$this->studentFieldIsLocallyLocked($student, 'academic.backlogs')) {
            $overview['backlogs'] = (int) $mapped['backlogs'];
        }

        $batch = trim((string) ($mapped['classBatch'] ?? ''));
        if ($batch !== '') {
            $overview['classBatch'] = $batch;
        }

        $collegeEmail = '';
        $personalEmail = trim((string) ($overview['personalEmail'] ?? ''));
        $savedPersonalEmail = trim((string) (
            (is_array($student['personal'] ?? null)
                ? ($student['personal']['personalEmail'] ?? $student['personal']['email'] ?? '')
                : '')
        ));
        $email = strtolower(trim((string) ($mapped['email'] ?? '')));
        if ($email !== '') {
            if ($this->isCollegeEmailAddress($email)) {
                $collegeEmail = $email;
            } elseif ($personalEmail === '' && $savedPersonalEmail === '') {
                $personalEmail = $email;
            }
        }
        $collegeFromAes = strtolower(trim((string) ($mapped['collegeEmail'] ?? '')));
        if ($collegeFromAes !== '' && $this->isCollegeEmailAddress($collegeFromAes)) {
            $collegeEmail = $collegeFromAes;
        }
        $personalFromAes = trim((string) ($mapped['personalEmail'] ?? ''));
        if ($personalFromAes !== '' && $savedPersonalEmail === '') {
            $personalEmail = $personalFromAes;
        }
        if ($savedPersonalEmail !== '') {
            $personalEmail = $savedPersonalEmail;
        }
        if ($collegeEmail !== '') {
            $overview['collegeEmail'] = $collegeEmail;
            $overview['email'] = $collegeEmail;
        } elseif ($personalEmail !== '') {
            $overview['personalEmail'] = $personalEmail;
            if (empty($overview['email'])) {
                $overview['email'] = $personalEmail;
            }
        }
        if ($savedPersonalEmail !== '') {
            $overview['personalEmail'] = $savedPersonalEmail;
        }
        $keepPhone = trim((string) (
            (is_array($student['personal'] ?? null) ? ($student['personal']['phone'] ?? '') : '')
        ));
        if ($keepPhone !== '') {
            $overview['phone'] = $keepPhone;
        }

        $photoUrl = trim((string) ($mapped['photoUrl'] ?? $placement['stud_photo'] ?? ''));
        if ($photoUrl !== '' && filter_var($photoUrl, FILTER_VALIDATE_URL)) {
            $overview['photoUrl'] = $photoUrl;
            $overview['photo'] = ['url' => $photoUrl, 'source' => 'aes'];
        }

        $deptName = trim((string) ($placement['departmentName'] ?? $placement['deptName'] ?? $placement['branch'] ?? $mapped['departmentName'] ?? $mapped['branch'] ?? ''));
        if ($deptName !== '') {
            $overview['departmentName'] = $deptName;
        }
        $deptCode = trim((string) ($placement['deptCode'] ?? $placement['department'] ?? $mapped['department'] ?? ''));
        if ($deptCode !== '') {
            $overview['department'] = $deptCode;
        } elseif ($deptName !== '') {
            $overview['department'] = $deptName;
        }

        return $overview;
    }

    /**
     * @param array<string, mixed>|null $user
     * @param array<string, mixed> $personal Stored MariaDB personal JSON (fallback only).
     * @param array<string, mixed> $placement
     * @param array<string, mixed> $mapped
     * @return array{collegeEmail: string, personalEmail: string, phone: string}
     */
    private function contactFieldsFromSources(?array $user, array $personal, array $placement, array $mapped): array
    {
        // Prefer student-saved personal contact when present; AES/placement fill gaps only.
        $savedPersonalEmail = trim((string) ($personal['personalEmail'] ?? $personal['email'] ?? ''));
        $savedPhone = trim((string) ($personal['phone'] ?? ''));

        $collegeEmail = strtolower(trim((string) ($mapped['collegeEmail'] ?? $placement['collegeEmail'] ?? '')));
        $personalEmail = $savedPersonalEmail !== ''
            ? $savedPersonalEmail
            : trim((string) ($mapped['personalEmail'] ?? $placement['personalEmail'] ?? ''));
        $phone = $savedPhone !== ''
            ? $savedPhone
            : trim((string) ($mapped['phone'] ?? $placement['phone'] ?? $placement['stud_mobiles'] ?? ''));

        $mappedEmail = strtolower(trim((string) ($mapped['email'] ?? '')));
        if ($collegeEmail === '' && $mappedEmail !== '' && $this->isCollegeEmailAddress($mappedEmail)) {
            $collegeEmail = $mappedEmail;
        } elseif ($personalEmail === '' && $mappedEmail !== '' && !$this->isCollegeEmailAddress($mappedEmail)) {
            $personalEmail = $mappedEmail;
        }

        $userEmail = strtolower(trim((string) ($user['email'] ?? '')));
        if ($collegeEmail === '' && $userEmail !== '' && $this->isCollegeEmailAddress($userEmail)) {
            $collegeEmail = $userEmail;
        }
        if ($personalEmail === '' && $userEmail !== '' && !$this->isCollegeEmailAddress($userEmail)) {
            $personalEmail = $userEmail;
        }

        if ($collegeEmail === '') {
            $collegeEmail = strtolower(trim((string) ($personal['collegeEmail'] ?? '')));
        }

        return [
            'collegeEmail'  => $collegeEmail,
            'personalEmail' => $personalEmail,
            'phone'         => $phone,
        ];
    }

    /**
     * @return array{placement: array<string, mixed>, mapped: array<string, mixed>, register: string}
     */
    private function trustedAesContextForRegister(string $register): array
    {
        $register = strtoupper(trim($register));
        if ($register === '') {
            return ['placement' => [], 'mapped' => [], 'register' => ''];
        }

        $placement = $this->placementProfileForRegister($register);
        if ($placement === []) {
            return ['placement' => [], 'mapped' => [], 'register' => $register];
        }

        $mapped = (new AesLoginService())->mapAesDetailsToUserFields($placement);
        if (!$this->aesPlacementMatchesRegister($placement, $mapped, $register)) {
            return ['placement' => [], 'mapped' => [], 'register' => $register];
        }

        return ['placement' => $placement, 'mapped' => $mapped, 'register' => $register];
    }

    /**
     * Match either the AES admission number or university register number.
     *
     * @param array<string, mixed> $placement
     * @param array<string, mixed> $mapped
     */
    private function aesPlacementMatchesRegister(array $placement, array $mapped, string $register): bool
    {
        $register = strtoupper(trim($register));
        if ($register === '') {
            return false;
        }

        foreach ([
            $placement['stud_admno'] ?? '',
            $placement['admno'] ?? '',
            $placement['registerno'] ?? '',
            $placement['registerNumber'] ?? '',
            $mapped['registerNumber'] ?? '',
            $mapped['admno'] ?? '',
        ] as $candidate) {
            $candidate = strtoupper(trim((string) $candidate));
            if (
                $candidate !== ''
                && (
                    $candidate === $register
                    || str_ends_with($candidate, $register)
                    || str_ends_with($register, $candidate)
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stream AES / remote student photo through the API (avoids browser mixed-content blocks).
     *
     * @param array<string, mixed> $ctx
     */
    public function streamStudentPhoto(string $studentId, array $ctx): void
    {
        $student = (new StudentModel())->findById($studentId);
        if (!$student) {
            Response::notFound('Student not found.');
        }
        if (!$this->studentInScope($student, $ctx)) {
            Response::forbidden('Student is outside your department scope.');
        }

        try {
            $student = (new AesLoginService())->refreshStudentPlacementData($student);
        } catch (\Throwable) {
            // continue with stored photo
        }

        $photo = is_array($student['photo'] ?? null) ? $student['photo'] : null;
        $photoUrl = (new AesApiService())->resolvePhotoUrl(trim((string) ($photo['url'] ?? '')));
        if ($photoUrl === '') {
            Response::notFound('Student photo not available.');
        }

        $downloaded = (new AesApiService())->downloadPhoto($photoUrl);
        if (!($downloaded['ok'] ?? false)) {
            Response::error('Could not load student photo.', 502);
        }
        $body = (string) ($downloaded['body'] ?? '');
        $contentType = (string) ($downloaded['contentType'] ?? 'image/jpeg');

        if ($contentType === '' || !str_starts_with(strtolower($contentType), 'image/')) {
            $contentType = 'image/jpeg';
        }

        header('Content-Type: ' . $contentType);
        header('Cache-Control: private, max-age=3600');
        echo $body;
        exit;
    }

    /**
     * @param array<string, mixed> $row Serialized student row (mutated in place for list APIs).
     * @param array<string, mixed> $student Raw student document.
     * @param array<string, mixed>|null $user Raw user document.
     * @return array<string, mixed>
     */
    public function enrichStudentListRow(array $row, array $student, ?array $user, bool $liveAes = true): array
    {
        $displayName = $liveAes
            ? $this->studentDisplayName($student, $user)
            : $this->localStudentDisplayName($student, $user);

        $photoUrl = '';
        $photoMeta = null;
        if ($liveAes) {
            $photo = (new AesLoginService())->resolveProfilePhoto($student, is_array($user) ? $user : []);
            $photoUrl = (string) ($photo['photoUrl'] ?? '');
            $photoMeta = $photo['photo'] ?? null;

            if ($photoUrl === '') {
                $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
                if ($register !== '') {
                    $placement = $this->placementProfileForRegister($register);
                    $photoUrl = trim((string) ($placement['photoUrl'] ?? $placement['stud_photo'] ?? ''));
                    if ($photoUrl !== '' && filter_var($photoUrl, FILTER_VALIDATE_URL)) {
                        $photoMeta = ['url' => $photoUrl, 'source' => 'aes'];
                    } else {
                        $photoUrl = '';
                    }
                }
            }
        } else {
            $stored = is_array($student['photo'] ?? null) ? $student['photo'] : null;
            $photoUrl = is_array($stored) ? trim((string) ($stored['url'] ?? '')) : '';
            if ($photoUrl === '' && is_array($user)) {
                $userPhoto = is_array($user['photo'] ?? null) ? $user['photo'] : null;
                $photoUrl = trim((string) ($user['photoUrl'] ?? (is_array($userPhoto) ? ($userPhoto['url'] ?? '') : '')));
                $stored = is_array($userPhoto) ? $userPhoto : $stored;
            }
            if ($photoUrl !== '' && filter_var($photoUrl, FILTER_VALIDATE_URL)) {
                $photoMeta = is_array($stored) ? $stored : ['url' => $photoUrl, 'source' => 'stored'];
            } else {
                $photoUrl = '';
            }
        }

        $userOut = $user ? (DocumentHelper::serialize($user) ?? []) : [];
        if ($displayName !== '') {
            $userOut['name'] = $displayName;
        }
        if ($photoUrl !== '') {
            $userOut['photoUrl'] = $photoUrl;
            $userOut['photo'] = $photoMeta ?? ['url' => $photoUrl, 'source' => 'stored'];
        }

        $row['user'] = $userOut !== [] ? $userOut : null;
        $row['displayName'] = $displayName;
        if ($photoUrl !== '') {
            $row['photoUrl'] = $photoUrl;
            $row['photo'] = $photoMeta ?? ['url' => $photoUrl, 'source' => 'stored'];
        }

        if ($liveAes) {
            return $this->applyAesPlacementFieldsToRow($row, $student);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed> $ctx
     */
    private function studentInScope(array $student, array $ctx): bool
    {
        if (!empty($ctx['isAdmin'])) {
            return true;
        }
        // AES directory / Open-profile synthetics have no PlaceHub departmentId.
        // Final-year lists are already scoped; allow when dept is unset or matches.
        if (!empty($student['aesOnly'])) {
            if (!empty($ctx['staffScope'])) {
                return StaffContext::studentMatchesScope($student, $ctx);
            }
            $scopeDept = (string) ($ctx['departmentId'] ?? '');
            if ($scopeDept === '') {
                return true;
            }
            $studentDept = (string) ($student['departmentId'] ?? '');

            return $studentDept === '' || $studentDept === $scopeDept;
        }
        if (!empty($ctx['staffScope'])) {
            return StaffContext::studentMatchesScope($student, $ctx);
        }
        $scopeDept = (string) ($ctx['departmentId'] ?? '');
        if ($scopeDept === '') {
            return true;
        }
        return (string) ($student['departmentId'] ?? '') === $scopeDept;
    }

    private function isCollegeEmailAddress(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }

        return str_contains($email, '@students.amaljyothi.ac.in')
            || str_contains($email, '@amaljyothi.ac.in')
            || str_ends_with($email, '@ajce.in')
            || (bool) preg_match('/@[a-z0-9.-]+\.ajce\.in$/', $email);
    }

    /**
     * Faculty / staff college mailbox (not a programme student subdomain).
     */
    private function isFacultyCollegeEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }
        if (str_contains($email, '@students.amaljyothi.ac.in')) {
            return false;
        }
        if (preg_match('/@(mca|cse|ece|eee|me|ce|it|cs|mba|mtech|ecea|mech|civil)\.ajce\.in$/', $email)) {
            return false;
        }

        return str_contains($email, '@amaljyothi.ac.in') || str_ends_with($email, '@ajce.in');
    }

    /**
     * Placement student list/search should exclude staff accounts and research (PHD) profiles.
     *
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $user
     * @param array<string, mixed> $row
     */
    private function isPlacementStudentListCandidate(array $student, ?array $user, array $row, bool $liveAes = true): bool
    {
        if (is_array($user)) {
            $userRole = (string) ($user['role'] ?? '');
            if ($userRole !== '' && $userRole !== 'student') {
                return false;
            }
        }

        $dept = is_array($row['department'] ?? null) ? $row['department'] : [];
        $deptCode = strtoupper(trim((string) ($row['departmentCode'] ?? $dept['code'] ?? '')));
        $deptName = strtoupper(trim((string) ($row['departmentName'] ?? $dept['name'] ?? '')));
        foreach ([$deptCode, $deptName] as $label) {
            if ($label === 'PHD' || str_contains($label, 'PHD')) {
                return false;
            }
        }

        $batch = strtoupper(trim((string) ($row['classBatch'] ?? $student['classBatch'] ?? '')));
        if (preg_match('/^PHD[-_]/', $batch)) {
            return false;
        }

        $userRow = is_array($row['user'] ?? null) ? $row['user'] : [];
        $emails = array_unique(array_filter([
            strtolower(trim((string) ($row['collegeEmail'] ?? ''))),
            strtolower(trim((string) ($user['email'] ?? ''))),
            strtolower(trim((string) ($userRow['email'] ?? ''))),
        ]));
        foreach ($emails as $email) {
            if ($this->isFacultyCollegeEmail($email)) {
                return false;
            }
        }

        if ($liveAes) {
            $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
            if ($register !== '') {
                $placement = $this->placementProfileForRegister($register);
                $course = strtoupper(trim((string) ($placement['stud_course'] ?? $placement['stud_cource_short'] ?? '')));
                if ($course === 'PHD' || str_contains($course, 'PHD')) {
                    return false;
                }
                $aesBatch = strtoupper(trim((string) ($placement['stud_class'] ?? '')));
                if (preg_match('/^PHD[-_]/', $aesBatch)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Merge AES placement profile fields into a serialized student list row.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $student
     * @return array<string, mixed>
     */
    private function applyAesPlacementFieldsToRow(array $row, array $student): array
    {
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
        if ($register === '') {
            return $row;
        }

        $ctx = $this->trustedAesContextForRegister($register);
        $placement = $ctx['placement'];
        $mapped = $ctx['mapped'];
        if ($placement === []) {
            return $row;
        }

        if (!empty($mapped['classBatch'])) {
            $row['classBatch'] = (string) $mapped['classBatch'];
        }

        $aesName = trim((new AesLoginService())->displayNameFromAesProfile($placement, $register));
        if ($aesName !== '' && $this->isUsablePersonName($aesName, $register)) {
            $row['displayName'] = $aesName;
            $userOut = is_array($row['user'] ?? null) ? $row['user'] : [];
            $userOut['name'] = $aesName;
            $row['user'] = $userOut;
            self::$placementNameCache[$register] = $aesName;
        }

        $academic = is_array($row['academic'] ?? null) ? $row['academic'] : (is_array($student['academic'] ?? null) ? $student['academic'] : []);
        if ((float) ($academic['cgpa'] ?? 0) <= 0 && !empty($mapped['cgpa']) && (float) $mapped['cgpa'] > 0) {
            $academic['cgpa'] = (float) $mapped['cgpa'];
        }
        if ((float) ($academic['marks10th'] ?? 0) <= 0 && !empty($mapped['marks10th']) && (float) $mapped['marks10th'] > 0) {
            $academic['marks10th'] = (float) $mapped['marks10th'];
        }
        if ((float) ($academic['marks12th'] ?? 0) <= 0 && !empty($mapped['marks12th']) && (float) $mapped['marks12th'] > 0) {
            $academic['marks12th'] = (float) $mapped['marks12th'];
            $academic['ugMarks'] = (float) $mapped['marks12th'];
        }
        if (isset($mapped['backlogs'])) {
            $academic['backlogs'] = (int) $mapped['backlogs'];
        }
        if ($academic !== []) {
            $row['academic'] = $academic;
        }

        $personal = is_array($row['personal'] ?? null) ? $row['personal'] : (is_array($student['personal'] ?? null) ? $student['personal'] : []);
        $contact = $this->contactFieldsFromSources(null, $personal, $placement, $mapped);
        if ($contact['phone'] !== '') {
            $personal['phone'] = $contact['phone'];
            $row['personal'] = $personal;
            $row['phone'] = $contact['phone'];
        }
        $gender = trim((string) ($mapped['gender'] ?? $personal['gender'] ?? ''));
        if ($gender !== '') {
            $personal['gender'] = $gender;
            $row['personal'] = $personal;
            $row['gender'] = $gender;
        }
        $maritalStatus = trim((string) ($personal['maritalStatus'] ?? $mapped['maritalStatus'] ?? ''));
        if ($maritalStatus === '') {
            $maritalStatus = (new AesLoginService())->normalizeMaritalStatus(trim((string) (
                $placement['stud_marital']
                ?? $placement['stud_maritalstatus']
                ?? $placement['maritalStatus']
                ?? $placement['marital_status']
                ?? $placement['marital']
                ?? ''
            )));
        }
        if ($maritalStatus !== '') {
            // Prefer already-saved student value; only fill AES when personal is empty.
            if (trim((string) ($personal['maritalStatus'] ?? '')) === '') {
                $personal['maritalStatus'] = $maritalStatus;
                $row['personal'] = $personal;
            }
            $row['maritalStatus'] = trim((string) ($personal['maritalStatus'] ?? $maritalStatus));
        }
        if ($contact['collegeEmail'] !== '') {
            $row['collegeEmail'] = $contact['collegeEmail'];
        }
        if ($contact['personalEmail'] !== '') {
            $row['personalEmail'] = $contact['personalEmail'];
        }

        $deptName = trim((string) ($mapped['departmentName'] ?? $mapped['branch'] ?? $placement['departmentName'] ?? $placement['deptName'] ?? $placement['branch'] ?? ''));
        if ($deptName !== '') {
            $row['departmentName'] = $deptName;
        }
        $deptCode = trim((string) ($mapped['department'] ?? $placement['deptCode'] ?? $placement['department'] ?? ''));
        if ($deptCode !== '') {
            $row['departmentCode'] = $deptCode;
        } elseif ($deptName !== '') {
            $row['departmentCode'] = $deptName;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $user
     */
    private function localStudentDisplayName(array $student, ?array $user): string
    {
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
        $name = is_array($user) ? trim((string) ($user['name'] ?? '')) : '';
        if ($this->isUsablePersonName($name, $register)) {
            return $name;
        }

        $personal = is_array($student['personal'] ?? null) ? $student['personal'] : [];
        $name = trim((string) ($personal['name'] ?? $personal['fullName'] ?? $student['displayName'] ?? ''));
        if ($this->isUsablePersonName($name, $register)) {
            return $name;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $user
     */
    private function studentDisplayName(array $student, ?array $user): string
    {
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
        if ($register !== '' && isset(self::$placementNameCache[$register]) && self::$placementNameCache[$register] !== '') {
            return self::$placementNameCache[$register];
        }

        $aes = new AesLoginService();
        if ($register !== '') {
            $placement = $this->placementProfileForRegister($register);
            $aesName = trim($aes->displayNameFromAesProfile($placement, $register));
            if ($aesName !== '' && $this->isUsablePersonName($aesName, $register)) {
                if (is_array($user) && !empty($user['_id']) && trim((string) ($user['name'] ?? '')) !== $aesName) {
                    (new UserModel())->updateUser((string) $user['_id'], ['name' => $aesName]);
                }
                self::$placementNameCache[$register] = $aesName;

                return $aesName;
            }
        }

        return $this->localStudentDisplayName($student, $user);
    }

    private function isUsablePersonName(string $name, string $register): bool
    {
        $name = trim($name);
        if ($name === '' || preg_match('/^\d+$/', $name)) {
            return false;
        }
        if ($register !== '' && strcasecmp($name, $register) === 0) {
            return false;
        }

        return (bool) preg_match('/[a-zA-Z]/', $name);
    }

    /**
     * @return array<string, mixed>
     */
    private function placementProfileForRegister(string $register): array
    {
        $register = strtoupper(trim($register));
        if ($register === '') {
            return [];
        }
        if (isset(self::$placementProfileCache[$register])) {
            return self::$placementProfileCache[$register];
        }

        $profile = [];
        try {
            $fetched = (new AesApiService())->fetchStudentPlacementProfile(['admno' => $register]);
            $profile = is_array($fetched) ? $fetched : [];
        } catch (\Throwable) {
            $profile = [];
        }

        self::$placementProfileCache[$register] = $profile;

        return $profile;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function filterStudentRows(array $rows, ?string $query): array
    {
        $query = trim((string) ($query ?? ''));
        if ($query === '') {
            return $rows;
        }
        $tokens = preg_split('/\s+/', strtolower($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === []) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->studentRowMatchesQuery($row, $tokens)
        ));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $tokens
     */
    private function studentRowMatchesQuery(array $row, array $tokens): bool
    {
        $user = is_array($row['user'] ?? null) ? $row['user'] : [];
        $dept = is_array($row['department'] ?? null) ? $row['department'] : [];
        $hay = strtolower(implode(' ', array_filter([
            (string) ($row['registerNumber'] ?? ''),
            (string) ($row['displayName'] ?? ''),
            (string) ($user['name'] ?? ''),
            (string) ($user['email'] ?? ''),
            (string) ($dept['code'] ?? ''),
            (string) ($dept['name'] ?? ''),
            (string) ($row['classBatch'] ?? ''),
            (string) ($row['placementCompany'] ?? ''),
            (string) ($row['placementRole'] ?? ''),
            (string) ((is_array($row['placement'] ?? null) ? ($row['placement']['company'] ?? '') : '')),
        ], static fn (string $v): bool => $v !== '')));

        foreach ($tokens as $token) {
            if (!str_contains($hay, $token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listPendingResumes(array $ctx): array
    {
        return $this->listResumeQueue($ctx, 'pending');
    }

    /**
     * Resume verification queue — one row per application (plus profile-only uploads).
     *
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function listResumeQueue(array $ctx, ?string $statusFilter = null): array
    {
        $filter = $this->applicationFilter($ctx, [
            'status' => ['$in' => [
                'applied', 'resume_pending', 'resume_verified', 'officer_approved',
                'company_review', 'shortlisted', 'selected', 'rejected',
            ]],
        ]);
        if (isset($filter['studentId']['$in']) && $filter['studentId']['$in'] === []) {
            return $this->appendProfileOnlyResumeRows($ctx, [], $statusFilter);
        }

        $apps = (new ApplicationModel())->findAll($filter, 500);
        $enriched = $this->enrichApplications($apps);
        $rows = [];
        $studentsWithAppRows = [];

        foreach ($enriched as $row) {
            $appStatus = (string) ($row['status'] ?? 'applied');
            if ($appStatus === 'withdrawn') {
                continue;
            }

            $queueStatus = $this->resumeQueueStatus($appStatus);
            if ($statusFilter !== null && $queueStatus !== $statusFilter) {
                continue;
            }

            if (empty($row['hasResume']) && empty($row['resumeFileName'])) {
                continue;
            }

            $studentId = (string) ($row['studentId'] ?? '');
            if ($studentId !== '') {
                $studentsWithAppRows[$studentId] = true;
            }

            $appId = (string) ($row['_id'] ?? $row['id'] ?? '');
            $fileName = (string) ($row['resumeFileName'] ?? '');
            $rows[] = [
                'id'                => $appId,
                'applicationId'     => $appId,
                'studentId'         => $studentId,
                'studentName'       => (string) ($row['studentName'] ?? ''),
                'registerNumber'    => (string) ($row['registerNumber'] ?? ''),
                'department'        => (string) ($row['department'] ?? ''),
                'company'           => (string) ($row['company'] ?? ''),
                'role'              => (string) ($row['role'] ?? ''),
                'fileName'          => $fileName,
                'validFormat'       => $this->resumeNameValid($row['studentName'] ?? '', $row['registerNumber'] ?? '', $fileName),
                'status'            => $queueStatus,
                'applicationStatus' => $appStatus,
                'submittedAt'       => $row['appliedAt'] ?? $row['createdAt'] ?? null,
                'hasResume'         => true,
            ];
        }

        return $this->appendProfileOnlyResumeRows($ctx, $rows, $statusFilter, $studentsWithAppRows);
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, bool> $skipStudentIds
     * @return array<int, array<string, mixed>>
     */
    private function appendProfileOnlyResumeRows(
        array $ctx,
        array $rows,
        ?string $statusFilter,
        array $skipStudentIds = []
    ): array {
        if ($statusFilter !== null && $statusFilter !== 'pending') {
            return $rows;
        }

        $studentModel = new StudentModel();
        $userModel = new UserModel();
        $deptModel = new DepartmentModel();
        $filter = PlacementOfficerContext::studentCollectionFilter($ctx);

        foreach ($studentModel->findAll($filter, 500) as $student) {
            $studentId = (string) $student['_id'];
            if (isset($skipStudentIds[$studentId])) {
                continue;
            }

            $resume = is_array($student['resume'] ?? null) ? $student['resume'] : [];
            if (!$resume || ($this->resumeFileForApplication([
                'studentId' => $studentId,
                'resume' => [],
            ]) === null) || !empty($resume['verified'])) {
                continue;
            }

            $user = $userModel->findById((string) ($student['userId'] ?? ''));
            $dept = $deptModel->findById((string) ($student['departmentId'] ?? ''));
            $fileName = (string) ($resume['filename'] ?? basename((string) ($resume['path'] ?? '')));

            $rows[] = [
                'id'                => 'profile-' . $studentId,
                'applicationId'     => null,
                'studentId'         => $studentId,
                'studentName'       => (string) ($user['name'] ?? ''),
                'registerNumber'    => (string) ($student['registerNumber'] ?? ''),
                'department'        => (string) ($dept['code'] ?? $dept['name'] ?? ''),
                'company'           => '—',
                'role'              => '—',
                'fileName'          => $fileName,
                'validFormat'       => $this->resumeNameValid($user['name'] ?? '', $student['registerNumber'] ?? '', $fileName),
                'status'            => 'pending',
                'applicationStatus' => null,
                'submittedAt'       => $resume['uploadedAt'] ?? null,
                'hasResume'         => true,
            ];
        }

        return $rows;
    }

    private function resumeQueueStatus(string $applicationStatus): string
    {
        return match ($applicationStatus) {
            'applied', 'resume_pending' => 'pending',
            'rejected' => 'rejected',
            default => 'approved',
        };
    }

    private function resumeNameValid(string $name, string $registerNumber, string $fileName): bool
    {
        if ($fileName === '') {
            return false;
        }
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'pdf';
    }

    public function streamStudentResume(string $studentId, array $ctx): void
    {
        $student = $this->resolveStudentRef($studentId);
        $canonicalId = is_array($student) ? (string) ($student['_id'] ?? $studentId) : $studentId;
        PlacementOfficerContext::assertStudentInDepartment($canonicalId, $ctx);
        $this->streamResolvedStudentResume($canonicalId, false);
    }

    /** Stream student resume without department scope (signed public report links). Opens PDF inline. */
    public function streamStudentResumeSigned(string $studentId): void
    {
        $student = $this->resolveStudentRef($studentId);
        $canonicalId = is_array($student) ? (string) ($student['_id'] ?? $studentId) : $studentId;
        $this->streamResolvedStudentResume($canonicalId, false);
    }

    private function streamResolvedStudentResume(string $studentId, bool $forceDownload = false): void
    {
        $candidates = $this->resumeFileCandidates(['studentId' => $studentId, 'resume' => []]);
        $this->streamFirstAvailableResume(
            $candidates,
            $forceDownload,
            $candidates === []
                ? 'No resume is stored for this student.'
                : 'Resume is on record but the file could not be loaded from storage.'
        );
    }

    /**
     * @param list<array{path: string, filename: string}> $candidates
     */
    private function streamFirstAvailableResume(array $candidates, bool $forceDownload, string $notFoundMessage): void
    {
        if ($candidates === []) {
            Response::notFound($notFoundMessage);
        }

        $storage = new ObjectStorageService();
        foreach ($candidates as $file) {
            $filename = $this->resumeDownloadFilename((string) ($file['filename'] ?? 'resume.pdf'), $forceDownload);
            $mime = $forceDownload
                ? 'application/pdf'
                : $storage->guessMime($filename);
            if ($mime === 'application/octet-stream') {
                $mime = 'application/pdf';
            }
            try {
                if (!headers_sent()) {
                    header_remove('Content-Type');
                }
                $storage->streamWithFallback(
                    (string) $file['path'],
                    $filename,
                    $mime,
                    !$forceDownload,
                    ObjectStorageService::FOLDER_RESUMES
                );
            } catch (\Throwable) {
                // Try the next stored location (profile vs library vs legacy path).
            }
        }

        Response::notFound($notFoundMessage);
    }

    private function resumeDownloadFilename(string $filename, bool $forcePdf): string
    {
        $filename = basename(str_replace('\\', '/', trim($filename)));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = 'resume.pdf';
        }
        if ($forcePdf && !str_ends_with(strtolower($filename), '.pdf')) {
            $base = pathinfo($filename, PATHINFO_FILENAME);
            $filename = ($base !== '' ? $base : 'resume') . '.pdf';
        }

        return $filename;
    }

    /**
     * Build Mongo filter for recruitment results from query string.
     *
     * @return array<string, mixed>
     */
    public function resultFilterFromRequest(): array
    {
        $filter = [];
        if (!empty($_GET['status'])) {
            $filter['status'] = $_GET['status'];
        }
        if (!empty($_GET['registerNumber'])) {
            $filter['registerNumber'] = strtoupper(trim((string) $_GET['registerNumber']));
        }
        if (!empty($_GET['driveId'])) {
            $driveId = (string) $_GET['driveId'];
            $company = trim((string) ($_GET['company'] ?? ''));
            $role = trim((string) ($_GET['role'] ?? ''));
            if ($company !== '' && $role !== '') {
                $filter['$or'] = [
                    ['driveId' => $driveId],
                    [
                        'company' => $company,
                        'role'    => $role,
                        '$or'     => [
                            ['driveId' => ['$exists' => false]],
                            ['driveId' => null],
                            ['driveId' => ''],
                        ],
                    ],
                ];
            } else {
                $filter['driveId'] = $driveId;
            }
        }
        return $filter;
    }

    /**
     * @param array<int, array<string, mixed>> $drives
     * @return array<int, array<string, mixed>>
     */
    public function enrichDrivesWithCompany(array $drives): array
    {
        $companyModel = new CompanyModel();
        $rows = [];
        foreach ($drives as $drive) {
            $row = DocumentHelper::serialize($drive);
            if ($row === null) {
                continue;
            }
            $companyId = (string) ($row['companyId'] ?? '');
            if ($companyId !== '') {
                $company = $companyModel->findById($companyId);
                $row['companyName'] = is_array($company) ? (string) ($company['companyName'] ?? '') : '';
            }

            $elig = is_array($row['eligibility'] ?? null) ? $row['eligibility'] : [];
            $package = trim((string) ($elig['package'] ?? $row['package'] ?? ''));
            $regDeadline = DriveLifecycle::registrationDeadline(is_array($drive) ? $drive : $row);
            $deadline = $regDeadline !== ''
                ? $regDeadline
                : trim((string) ($elig['deadline'] ?? $row['deadline'] ?? ''));
            $jobType = trim((string) ($elig['jobType'] ?? $row['jobType'] ?? ''));
            $mode = trim((string) ($elig['mode'] ?? $row['mode'] ?? ''));
            // Do not invent a registration deadline from recruitment date — that
            // made past drive days look open while showing a false deadline.
            $row['package'] = $package;
            $row['deadline'] = $deadline;
            $row['jobType'] = $jobType;
            $row['mode'] = $mode;
            $row['status'] = DriveLifecycle::effectiveStatus(is_array($drive) ? $drive : $row);
            $row['eligibility'] = array_merge($elig, [
                'package'  => $package,
                // Keep explicit registration deadline in eligibility for clients;
                // do not overwrite with recruitment-date fallback.
                'deadline' => $regDeadline !== '' ? $regDeadline : trim((string) ($elig['deadline'] ?? '')),
                'jobType'  => $jobType,
                'mode'     => $mode,
            ]);

            $hasShortlistDoc = trim((string) ($row['shortlistDocument'] ?? '')) !== ''
                || trim((string) ($row['shortlistDocumentName'] ?? '')) !== '';
            $row['hasShortlistDocument'] = $hasShortlistDoc;
            $row['shortlistDocumentName'] = (string) ($row['shortlistDocumentName'] ?? '');
            $row['shortlistUploadedAt'] = (string) ($row['shortlistUploadedAt'] ?? '');
            if ($hasShortlistDoc) {
                $driveId = (string) ($row['id'] ?? $row['_id'] ?? '');
                $row['shortlistDocumentUrl'] = $driveId !== ''
                    ? '/api/officer/drives/' . rawurlencode($driveId) . '/shortlist-document'
                    : '';
            } else {
                $row['shortlistDocumentUrl'] = '';
            }
            unset($row['shortlistDocument'], $row['shortlistUploadedBy']);

            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $filter
     * @return array<int, array<string, mixed>>
     */
    public function listResults(array $ctx, array $filter = []): array
    {
        $results = (new RecruitmentResultModel())->list($filter, 500);
        if ($ctx['isAdmin']) {
            return DocumentHelper::serializeMany($results);
        }

        $allowed = array_flip(PlacementOfficerContext::registerNumbersInDepartment($ctx));
        $filtered = array_values(array_filter(
            $results,
            fn (array $r) => isset($allowed[strtoupper((string) ($r['registerNumber'] ?? ''))])
        ));

        return DocumentHelper::serializeMany($filtered);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function dashboardStats(array $ctx, bool $includeExtended = true): array
    {
        $studentModel = new StudentModel();
        $applicationModel = new ApplicationModel();
        $driveModel = new DriveModel();
        $userModel = new UserModel();

        // Total Students KPI = AES directory + local roster in scope (not login-account count).
        $totalStudents = $this->countFinalYearStudentsForScope($ctx);
        $studentFilter = PlacementOfficerContext::studentCollectionFilter($ctx);
        $placedStudents = $studentModel->count(array_merge($studentFilter, ['placed' => true]));

        // Lite dashboard: headline counts only — skip pending user scans and drive payload loops.
        if (!$includeExtended) {
            if ($ctx['isAdmin']) {
                $activeDrives = $driveModel->count(['status' => ['$ne' => 'closed']]);
            } else {
                $filter = PlacementOfficerContext::driveCollectionFilter($ctx) ?? [];
                $activeDrives = $driveModel->count(array_merge($filter, ['status' => ['$ne' => 'closed']]));
            }

            return [
                'totalStudents'       => $totalStudents,
                'placedStudents'      => $placedStudents,
                'placementPercentage' => $totalStudents > 0
                    ? round(($placedStudents / $totalStudents) * 100, 1)
                    : 0,
                'pendingApprovals'    => 0,
                'pendingStudents'     => 0,
                'pendingApplications' => 0,
                'pendingResumes'      => 0,
                'activeDrives'        => $activeDrives,
                'totalCompanies'      => (new CompanyModel())->count([]),
                'totalStaff'          => $userModel->count(['role' => 'staff']),
                'totalAlumni'         => $userModel->count(['role' => 'alumni']),
                'salaryAnalytics'     => ['highest' => 0, 'lowest' => 0, 'average' => 0, 'median' => 0],
                'branchStatistics'    => [],
                'companyStatistics'   => [],
                'hiringTrend'         => null,
                'hiringTrendLastYear' => null,
                'department'          => $ctx['department']
                    ? DocumentHelper::serialize($ctx['department'])
                    : null,
            ];
        }

        $pendingStudents = 0;

        if ($ctx['isAdmin']) {
            $pendingStudents = $userModel->count(['role' => 'student', 'approved' => false]);
        } else {
            $userIds = PlacementOfficerContext::userIdsInDepartment($ctx);
            if ($userIds !== []) {
                $oids = array_values(array_filter(array_map(
                    fn (string $id) => Security::toObjectId($id),
                    $userIds
                )));
                $pendingStudents = $userModel->count([
                    'role'     => 'student',
                    'approved' => false,
                    '_id'      => ['$in' => $oids],
                ]);
            }
        }

        $appFilter = $this->applicationFilter($ctx, [
            'status' => ['$in' => ['applied', 'resume_verified', 'resume_pending']],
        ]);
        $pendingApplications = isset($appFilter['studentId']['$in']) && $appFilter['studentId']['$in'] === []
            ? 0
            : $applicationModel->count($appFilter);

        // Count only — never materialize the full resume queue on dashboard boot.
        $resumeFilter = $this->applicationFilter($ctx, [
            'status' => ['$in' => ['applied', 'resume_pending']],
        ]);
        $pendingResumes = isset($resumeFilter['studentId']['$in']) && $resumeFilter['studentId']['$in'] === []
            ? 0
            : $applicationModel->count($resumeFilter);

        if ($ctx['isAdmin']) {
            $activeDrives = $driveModel->count(['status' => ['$ne' => 'closed']]);
        } else {
            $filter = PlacementOfficerContext::driveCollectionFilter($ctx);
            $candidates = $driveModel->findAll(array_merge($filter, ['status' => ['$ne' => 'closed']]), 200);
            $activeDrives = count(array_filter(
                $candidates,
                static fn (array $drive): bool => PlacementOfficerContext::driveMatchesDepartment($drive, $ctx)
            ));
        }

        $base = [
            'totalStudents'       => $totalStudents,
            'placedStudents'      => $placedStudents,
            'placementPercentage' => $totalStudents > 0
                ? round(($placedStudents / $totalStudents) * 100, 1)
                : 0,
            'pendingApprovals'    => $pendingStudents + $pendingResumes,
            'pendingStudents'     => $pendingStudents,
            'pendingApplications' => $pendingApplications,
            'pendingResumes'      => $pendingResumes,
            'activeDrives'        => $activeDrives,
            'totalCompanies'      => (new CompanyModel())->count([]),
            'totalStaff'          => $userModel->count(['role' => 'staff']),
            'totalAlumni'         => $userModel->count(['role' => 'alumni']),
            'salaryAnalytics'     => ['highest' => 0, 'lowest' => 0, 'average' => 0, 'median' => 0],
            'branchStatistics'    => [],
            'companyStatistics'   => [],
            'hiringTrend'         => null,
            'hiringTrendLastYear' => null,
            'department'          => $ctx['department']
                ? DocumentHelper::serialize($ctx['department'])
                : null,
        ];

        if (!$includeExtended) {
            return $base;
        }

        $deptId = $ctx['isAdmin'] ? null : ($ctx['departmentId'] ?? null);
        $extended = (new AnalyticsService())->getExtendedAnalytics($deptId);

        return array_merge($base, [
            'totalCompanies'      => $extended['totals']['companies'] ?? $base['totalCompanies'],
            'salaryAnalytics'     => $extended['salaryAnalytics'] ?? $base['salaryAnalytics'],
            'branchStatistics'    => $extended['branchStatistics'] ?? [],
            'companyStatistics'   => $extended['companyStatistics'] ?? [],
            'hiringTrend'         => $extended['hiringTrend'] ?? null,
            'hiringTrendLastYear' => $extended['hiringTrendLastYear'] ?? null,
        ]);
    }

    public function assertApplicationInScope(string $appId, array $ctx): array
    {
        $app = (new ApplicationModel())->findById($appId);
        if (!$app) {
            Response::notFound('Application not found.');
        }
        PlacementOfficerContext::assertStudentInDepartment((string) ($app['studentId'] ?? ''), $ctx);
        return $app;
    }

    public function assertResultRegisterInScope(string $registerNumber, array $ctx): void
    {
        if ($ctx['isAdmin']) {
            return;
        }
        $student = (new StudentModel())->findByRegisterNumber($registerNumber);
        if (!$student || (string) ($student['departmentId'] ?? '') !== $ctx['departmentId']) {
            Response::forbidden('This student does not belong to your department.');
        }
    }

    /**
     * Resolve a student profile by MariaDB id, linked user id, or register number.
     * Accepts AES admno, university register (with/without spaces or hyphens), and related keys.
     *
     * @return array<string, mixed>|null
     */
    public function resolveStudentRef(string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        $studentModel = new StudentModel();
        $student = $studentModel->findById($ref);
        if ($student) {
            return $student;
        }

        $student = $studentModel->findByUserId($ref);
        if ($student) {
            return $student;
        }

        foreach ($this->studentRefLookupKeys($ref) as $key) {
            $student = $this->findLocalStudentByLookupKey($studentModel, $key);
            if ($student) {
                return $student;
            }
        }

        foreach ($this->studentRefLookupKeys($ref) as $key) {
            if (preg_match('/^\d{4,12}$/', $key) !== 1
                && preg_match('/^[A-Z0-9-]{5,30}$/', $key) !== 1
            ) {
                continue;
            }
            $fromAes = $this->syntheticStudentFromAes($key);
            if ($fromAes) {
                return $fromAes;
            }
        }

        return null;
    }

    /**
     * Normalised register / admno variants officers commonly type.
     *
     * @return list<string>
     */
    private function studentRefLookupKeys(string $ref): array
    {
        $upper = strtoupper(trim($ref));
        $noSpace = preg_replace('/\s+/', '', $upper) ?? $upper;
        $alnum = preg_replace('/[^A-Z0-9]/', '', $upper) ?? $upper;
        $keys = [];
        foreach ([$upper, $noSpace, $alnum] as $key) {
            $key = trim($key);
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        // AJC25MCA2017 → AJC25MCA-2017 (common university register shape)
        if (preg_match('/^([A-Z]+\d+[A-Z]+)(\d{3,5})$/', $alnum, $m) === 1) {
            $hyphenated = $m[1] . '-' . $m[2];
            if (!in_array($hyphenated, $keys, true)) {
                $keys[] = $hyphenated;
            }
        }

        return $keys;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLocalStudentByLookupKey(StudentModel $studentModel, string $key): ?array
    {
        $key = strtoupper(trim($key));
        if ($key === '') {
            return null;
        }
        $student = $studentModel->findByRegisterNumber($key);
        if ($student) {
            return $student;
        }
        foreach (['admno', 'stud_admno', 'registerno'] as $field) {
            $found = $studentModel->findOne([$field => $key]);
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Build a minimal PlaceHub-shaped student when AES has the directory row but Mongo does not.
     * Prefer an existing local profile when AES returns admno / university register.
     *
     * @return array<string, mixed>|null
     */
    private function syntheticStudentFromAes(string $register): ?array
    {
        try {
            $placement = (new AesApiService())->fetchStudentPlacementProfile(['admno' => $register]);
            if ($placement === [] && preg_match('/^[A-Z]/', $register) === 1) {
                $placement = (new AesApiService())->fetchStudentPlacementProfile([
                    'registerno' => $register,
                    'registerNumber' => $register,
                ]);
            }
        } catch (\Throwable) {
            return null;
        }
        if ($placement === []) {
            return null;
        }

        $admno = strtoupper(trim((string) (
            $placement['admno']
            ?? $placement['stud_admno']
            ?? $placement['registerNumber']
            ?? $register
        )));
        $regNo = strtoupper(trim((string) (
            $placement['registerno']
            ?? $placement['registerNumber']
            ?? ''
        )));
        $local = $this->findLocalStudentByAesKeys($admno, $regNo !== '' ? $regNo : $register);
        if ($local) {
            return $local;
        }

        $name = trim((string) ($placement['stud_name'] ?? $placement['name'] ?? ''));
        $photoUrl = trim((string) ($placement['photoUrl'] ?? $placement['stud_photo'] ?? ''));
        $cgpa = isset($placement['cgpa']) && is_numeric($placement['cgpa']) ? (float) $placement['cgpa'] : 0.0;
        $backlogs = isset($placement['backlogs'])
            ? (int) $placement['backlogs']
            : (isset($placement['backlog']) ? (int) $placement['backlog'] : 0);

        return [
            '_id'            => $admno,
            'registerNumber' => $admno,
            'admno'          => $admno,
            'registerno'     => $regNo !== '' ? $regNo : $register,
            'classBatch'     => trim((string) ($placement['classBatch'] ?? $placement['stud_class'] ?? '')),
            'aesOnly'        => true,
            'personal'       => [
                'phone'          => trim((string) ($placement['phone'] ?? $placement['stud_mobiles'] ?? '')),
                'personalEmail'  => trim((string) ($placement['personalEmail'] ?? $placement['stud_personal_mails'] ?? '')),
                'collegeEmail'   => trim((string) ($placement['collegeEmail'] ?? $placement['stud_ajce_mails'] ?? '')),
                'fullName'       => $name,
            ],
            'academic'       => [
                'cgpa'     => $cgpa,
                'backlogs' => $backlogs,
            ],
            'photo'          => ($photoUrl !== '' && filter_var($photoUrl, FILTER_VALIDATE_URL))
                ? ['url' => $photoUrl, 'source' => 'aes']
                : null,
            'placed'         => false,
            'policyAccepted' => false,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function studentPipelineForScope(string $studentRef, array $ctx): array
    {
        $student = $this->resolveStudentRef($studentRef);
        if (!$student) {
            Response::notFound('Student not found.');
        }
        if (!empty($student['aesOnly'])) {
            if (!$this->studentInScope($student, $ctx)) {
                Response::forbidden('Student is outside your department scope.');
            }
        } else {
            PlacementOfficerContext::assertStudentInDepartment((string) ($student['_id'] ?? ''), $ctx);
            if (!empty($ctx['staffScope'])) {
                StaffContext::assertStudentInScope($student, [
                    'departmentId' => $ctx['departmentId'] ?? '',
                    'profile'      => $ctx['profile'] ?? null,
                ]);
            }
        }

        return $this->buildStudentPipeline($student);
    }

    /**
     * @param array<string, mixed> $student
     * @return array<int, array<string, mixed>>
     */
    public function buildStudentPipeline(array $student): array
    {
        $studentId = (string) ($student['_id'] ?? '');
        $register = strtoupper(trim((string) ($student['registerNumber'] ?? '')));
        $placed = ($student['placed'] ?? false) === true;

        $apps = (new ApplicationModel())->findByStudent($studentId);
        $pipeline = [];
        foreach ($this->enrichApplications($apps) as $row) {
            $pipeline[] = [
                'id'             => (string) ($row['id'] ?? $row['_id'] ?? ''),
                'company'        => (string) ($row['company'] ?? ''),
                'role'           => (string) ($row['role'] ?? ''),
                'stage'          => (string) ($row['stage'] ?? ''),
                'status'         => (string) ($row['status'] ?? ''),
                'appliedAt'      => (string) ($row['appliedAt'] ?? $row['createdAt'] ?? ''),
                'registerNumber' => (string) ($row['registerNumber'] ?? $register),
                'source'         => 'campus',
            ];
        }

        $self = $student['selfPlacement'] ?? null;
        $selfCompanyKeys = [];
        if (is_array($self) && (string) ($self['companyName'] ?? '') !== '') {
            $selfCompany = (string) $self['companyName'];
            $selfRole = (string) ($self['role'] ?? '');
            $selfCompanyKeys[$this->pipelineCompanyKey($selfCompany)] = true;
            $pipeline[] = [
                'id'             => 'self-placement',
                'company'        => $selfCompany,
                'role'           => $selfRole,
                'stage'          => 'self_reported',
                'status'         => ($placed || (string) ($self['status'] ?? '') === 'approved') ? 'placed' : (string) ($self['status'] ?? 'pending'),
                'appliedAt'      => $this->pipelineTimestamp($self['submittedAt'] ?? null),
                'registerNumber' => (string) ($student['registerNumber'] ?? ''),
                'source'         => 'self_placement',
                'companyAddress' => (string) ($self['companyAddress'] ?? ''),
            ];
        }

        $history = is_array($student['placementHistory'] ?? null) ? $student['placementHistory'] : [];
        foreach ($history as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (is_array($self) && ($entry['type'] ?? '') === 'self_reported') {
                continue;
            }
            $company = (string) ($entry['company'] ?? '');
            if ($company === '') {
                continue;
            }
            $pipeline[] = [
                'id'             => 'history-' . $idx,
                'company'        => $company,
                'role'           => (string) ($entry['role'] ?? ''),
                'stage'          => (string) ($entry['type'] ?? 'placement'),
                'status'         => (string) ($entry['status'] ?? ($placed ? 'placed' : 'pending')),
                'appliedAt'      => $this->pipelineTimestamp($entry['date'] ?? null),
                'registerNumber' => (string) ($student['registerNumber'] ?? ''),
                'source'         => 'history',
            ];
        }

        $resultFilter = $register !== '' ? ['registerNumber' => $register] : [];
        foreach ((new RecruitmentResultModel())->list($resultFilter, 50) as $result) {
            $company = (string) ($result['company'] ?? '');
            $companyKey = $this->pipelineCompanyKey($company);
            // Self-placement already upserts a recruitment result — show only the self-reported row.
            if ($companyKey !== '' && isset($selfCompanyKeys[$companyKey])) {
                continue;
            }
            $status = (string) ($result['status'] ?? 'selected');
            $serialized = DocumentHelper::serialize($result) ?? [];
            $pipeline[] = [
                'id'             => 'result-' . (string) ($result['_id'] ?? ''),
                'company'        => $company,
                'role'           => (string) ($result['role'] ?? ''),
                'stage'          => 'company_selection',
                'status'         => $status === 'rejected' ? 'rejected' : 'selected',
                'appliedAt'      => (string) ($serialized['updatedAt'] ?? $serialized['createdAt'] ?? ''),
                'registerNumber' => (string) ($result['registerNumber'] ?? $register),
                'source'         => 'recruitment_result',
            ];
        }

        return $pipeline;
    }

    private function pipelineCompanyKey(string $company): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $company) ?? $company));
    }

    private function pipelineTimestamp(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_array($value)) {
            $serialized = DocumentHelper::serialize(['at' => $value]);

            return (string) ($serialized['at'] ?? '');
        }

        return (string) $value;
    }
}
