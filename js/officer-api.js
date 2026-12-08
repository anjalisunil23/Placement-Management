/**
 * Placement Officer API helpers — department-scoped endpoints.
 */
const OfficerApi = {
  id(doc) { return doc?.id || doc?._id || ''; },

  profileStudentId(row) {
    for (const c of [row?.studentId, row?._id, row?.id]) {
      const s = String(c || '').trim();
      if (/^[a-f\d]{24}$/i.test(s)) return s;
    }
    return String(row?.studentId || row?._id || '').trim();
  },

  mapStudentRow(row) {
    const u = row.user || {};
    const dept = row.department || {};
    const chances = row.placementChances || {};
    const selfPlacement = row.selfPlacement && typeof row.selfPlacement === 'object' ? row.selfPlacement : null;
    const isPlaced = !!row.placed;
    const photoUrl = row.photoUrl || u.photoUrl || row.photo?.url || u.photo?.url || '';
    let placementStatus = 'registered';
    if (isPlaced) placementStatus = 'placed';
    else if (selfPlacement?.status === 'pending') placementStatus = 'pending_placement';
    const academic = row.academic || {};
    const personal = row.personal || {};
    const email = u.email || '';
    const isCollege = /@(students\.)?amaljyothi\.ac\.in$/i.test(email) || /\.ajce\.in$/i.test(email);
    const studentId = OfficerApi.profileStudentId(row) || OfficerApi.id(row);
    const nestedUserId = OfficerApi.id(u);
    const userId = nestedUserId || null;
    const hasLogin = !!(userId && /^[a-f\d]{24}$/i.test(userId));
    return {
      id: hasLogin ? userId : studentId,
      userId: hasLogin ? userId : null,
      studentId,
      hasLogin,
      role: 'student',
      name: row.displayName || u.name || row.name || personal.name || personal.fullName || '',
      email: row.collegeEmail || (isCollege ? email : (row.personalEmail || personal.personalEmail || email)),
      collegeEmail: row.collegeEmail || (isCollege ? email : (personal.collegeEmail || '')),
      personalEmail: row.personalEmail || personal.personalEmail || personal.email || (!isCollege ? email : ''),
      phone: row.phone || personal.phone || '',
      registerNumber: row.registerNumber || row.admno || '',
      admno: row.admno || row.registerNumber || '',
      aesOnly: !!row.aesOnly,
      isNew: !!(row.isNew || row.aesOnly),
      department: row.departmentCode || dept.code || dept.name || '',
      departmentName: row.departmentName || dept.name || dept.code || ''
        || (typeof resolveCollegeProgrammeLabel === 'function'
          ? (resolveCollegeProgrammeLabel(row.departmentCode || dept.code) || '')
          : ''),
      classBatch: row.classBatch || '',
      year: row.year || '',
      semester: row.semester || '',
      cgpa: academic.cgpa ?? row.academic?.cgpa ?? null,
      marks10th: academic.marks10th ?? row.academic?.marks10th ?? null,
      marks12th: academic.marks12th ?? row.academic?.marks12th ?? row.academic?.ugMarks ?? null,
      ugMarks: academic.ugMarks ?? row.academic?.ugMarks ?? row.academic?.marks12th ?? null,
      backlogs: academic.backlogs ?? row.academic?.backlogs ?? 0,
      photoUrl: row.photo?.url || row.photoUrl || '',
      status: !hasLogin ? 'no_login' : (u.approved ? 'approved' : 'pending'),
      blocked: hasLogin && u.status === 'blocked',
      placed: isPlaced,
      selfPlacement,
      placementStatus,
      placementCompany: row.placementCompany || row.placement?.company || row.placement?.companyName || '',
      placementRole: row.placementRole || row.placement?.role || row.placement?.jobRole || '',
      placementPackage: row.placementPackage || row.placement?.package || row.placement?.ctc || row.placement?.salary || '',
      placedAt: row.placedAt || row.placement?.placedAt || row.placement?.date || '',
      photo: row.photo || u.photo || null,
      chancesUsed: chances.used ?? 0,
      chancesMax: (chances.used ?? 0) + (chances.remaining ?? 0),
      resumeStatus: row.resume?.verified ? 'approved' : (row.resume?.path ? 'pending' : 'none'),
      policyAccepted: !!(row.policyAccepted),
      policyAcceptedAt: row.policyAcceptedAt || '',
      policyVersion: row.policyVersion || '',
      studRole: row.studRole || row.stud_role || '',
      stud_role: row.stud_role || row.studRole || '',
      registrationStatus: row.registrationStatus || '',
    };
  },

  mapDrive(d) {
    const rawStatus = String(d.status || '').toLowerCase();
    const statusMap = { scheduled: 'Open', ongoing: 'Ongoing', completed: 'Completed', closed: 'Closed', draft: 'Not published', unpublished: 'Not published' };
    let status = statusMap[rawStatus] || d.status || 'Open';
    const meta = typeof driveResultMeta === 'function' ? driveResultMeta(d) : { company: d.companyName || d.company || '', role: d.title || d.role || '' };
    const elig = (d.eligibility && typeof d.eligibility === 'object') ? d.eligibility : {};
    const pkg = String(elig.package || d.package || '').trim();
    const deadline = String(elig.deadline || d.registrationDeadline || '').trim();
    const displayDeadline = String(elig.deadline || d.deadline || d.registrationDeadline || '').trim();
    const jobType = String(elig.jobType || d.jobType || '').trim();
    const recruitmentDate = String(d.recruitmentDate || d.date || '').trim();
    const mode = String(d.mode || elig.mode || '').trim();
    const location = String(d.location || elig.location || '').trim();
    const minCgpa = elig.minCgpa ?? d.minCgpa ?? '';
    const maxBacklogs = elig.maxBacklogs ?? d.maxBacklogs ?? '';
    // After registration deadline → Closed (unless already Completed).
    if (status !== 'Completed' && status !== 'Not published' && /^\d{4}-\d{2}-\d{2}/.test(deadline)) {
      const today = new Date();
      const todayStr = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
      if (todayStr > deadline.slice(0, 10)) status = 'Closed';
    }
    return {
      id: OfficerApi.id(d),
      company: meta.company || d.companyName || d.company || '',
      companyId: d.companyId || '',
      role: meta.role || (() => {
      const title = String(d.title || '').trim();
      if (title.includes('—')) return title.split('—').pop().trim();
      if (title.includes(' - ')) return title.split(' - ').pop().trim();
      return '';
    })() || d.role || '',
      title: d.title || '',
      type: d.type || 'pooled',
      jobType: jobType || '—',
      date: recruitmentDate,
      recruitmentDate: recruitmentDate || '—',
      time: d.time || '10:00',
      package: pkg || '—',
      deadline: (displayDeadline && displayDeadline !== 'TBD') ? displayDeadline : '—',
      mode: mode || '—',
      location: location || '—',
      minCgpa,
      maxBacklogs,
      description: String(elig.description || d.description || '').trim(),
      technicalStack: String(elig.technicalStack || d.technicalStack || '').trim(),
      internshipDuration: String(elig.internshipDuration || d.internshipDuration || '').trim(),
      dateOfJoining: String(elig.dateOfJoining || d.dateOfJoining || '').trim(),
      internshipStipend: String(elig.internshipStipend || d.internshipStipend || '').trim(),
      selectionProcess: String(elig.selectionProcess || d.selectionProcess || '').trim(),
      vacancies: String(elig.vacancies ?? d.vacancies ?? '').trim(),
      jdFile: String(d.jdFile || '').trim(),
      jdFileName: String(d.jdFileName || '').trim(),
      branches: typeof formatDriveBranches === 'function'
        ? formatDriveBranches(d.branches ?? elig.branches ?? '')
        : (Array.isArray(d.branches) ? d.branches.join(', ') : (d.branches || '')),
      tier: d.tier || 'Tier 2',
      eligibility: { ...elig, package: pkg, deadline: deadline || elig.deadline || '', jobType, mode, location, minCgpa, maxBacklogs },
      selectionRounds: Array.isArray(d.selectionRounds) ? d.selectionRounds : [],
      roundProgression: String(d.roundProgression || 'parallel').toLowerCase() === 'sequential' ? 'sequential' : 'parallel',
      applicationFields: Array.isArray(d.applicationFields) ? d.applicationFields : [],
      status,
      statusCls: { Open: 'success', Ongoing: 'info', Completed: 'primary', Closed: 'muted' }[status] || 'muted',
      applied: d.applied ?? 0,
      profile: d.profile || 'General',
      hasShortlistDocument: !!(d.hasShortlistDocument || d.shortlistDocumentName),
      shortlistDocumentName: d.shortlistDocumentName || '',
      shortlistUploadedAt: d.shortlistUploadedAt || '',
      shortlistDocumentUrl: d.shortlistDocumentUrl || '',
      _fromApi: true,
    };
  },

  mapResumeRow(r) {
    const id = OfficerApi.id(r);
    const applicationId = r.applicationId ?? null;
    const studentId = r.studentId || '';
    const hasResume = r.hasResume === true || !!(r.resumePath || r.fileName || r.resumeFileName);
    let resumeUrl = '';
    if (hasResume && (applicationId || studentId)) {
      resumeUrl = applicationId
        ? `${API_BASE}/officer/applications/${encodeURIComponent(applicationId)}/resume`
        : `${API_BASE}/officer/students/${encodeURIComponent(studentId)}/resume`;
    }
    return {
      id,
      applicationId,
      studentId,
      studentName: r.studentName || '',
      registerNumber: r.registerNumber || '',
      department: r.department || '',
      company: r.company || '—',
      role: r.role || '—',
      fileName: r.fileName || '',
      validFormat: r.validFormat !== false,
      status: r.status || 'pending',
      applicationStatus: r.applicationStatus || '',
      submittedAt: r.submittedAt || '',
      hasResume,
      resumeUrl,
    };
  },

  mapApplication(a) {
    const id = OfficerApi.id(a);
    const hasResume = !!(a.hasResume || a.resumePath || a.resumeFileName);
    const certificates = (Array.isArray(a.certificates) ? a.certificates : []).map((c, i) => {
      const index = Number.isFinite(Number(c.index)) ? Number(c.index) : i;
      return {
        index,
        fileName: c.fileName || '',
        label: c.label || c.fileName || `Certificate ${index + 1}`,
        url: `${API_BASE}/officer/applications/${encodeURIComponent(id)}/certificates/${encodeURIComponent(index)}`,
      };
    });
    return {
      id,
      driveId: a.driveId || '',
      studentId: a.studentId || '',
      studentName: a.studentName || '',
      registerNumber: a.registerNumber || '',
      department: a.department || '',
      email: a.email || a.collegeEmail || '',
      phone: a.phone || '',
      cgpa: a.cgpa ?? null,
      company: a.company || '',
      role: a.role || '',
      stage: a.stage || a.status || '',
      status: a.status || 'pending',
      appliedAt: a.appliedAt || a.createdAt || '',
      resumeLabel: a.resumeLabel || '',
      resumeFileName: a.resumeFileName || '',
      hasResume,
      resumeUrl: hasResume ? `${API_BASE}/officer/applications/${encodeURIComponent(id)}/resume` : '',
      certificates,
      certificateCount: certificates.length || Number(a.certificateCount || 0),
      customAnswers: Array.isArray(a.customAnswers) ? a.customAnswers : [],
      applicantDob: a.applicantDob || '',
      applicantAge: a.applicantAge ?? null,
      roundOutcomes: Array.isArray(a.roundOutcomes) ? a.roundOutcomes : [],
    };
  },

  async fetchProfile() {
    const res = await api('/officer/profile');
    return res.success ? res.data : null;
  },

  async fetchDashboard(opts = {}) {
    const qs = opts.lite ? '?lite=1' : '';
    const res = await api('/officer/dashboard' + qs);
    return res.success ? res.data : null;
  },

  async fetchStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/officer/students' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => OfficerApi.mapStudentRow(s));
  },

  async fetchFinalYearStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/officer/students/final-year' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => OfficerApi.mapStudentRow(s));
  },

  async fetchPlacedStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/officer/students/placed' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => OfficerApi.mapStudentRow(s));
  },

  async fetchPendingSelfPlacements(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/officer/students/self-placement/pending' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => OfficerApi.mapStudentRow(s));
  },

  async fetchStudentProfile(studentId, registerNumber = '') {
    const qs = registerNumber ? `?registerNumber=${encodeURIComponent(registerNumber)}` : '';
    const res = await api(`/officer/students/${encodeURIComponent(studentId)}/profile${qs}`);
    return res.success && res.data ? res.data : null;
  },

  async fetchStudentPipeline(studentId) {
    const res = await api(`/officer/students/${encodeURIComponent(studentId)}/pipeline`);
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data;
  },

  selfPlacementBase(studentId) {
    return `/officer/students/${encodeURIComponent(studentId)}/self-placement`;
  },

  selfPlacementOfferLetterUrl(studentId) {
    return `${API_BASE}/officer/students/${encodeURIComponent(studentId)}/self-placement/offer-letter`;
  },

  selfPlacementCompanyIdUrl(studentId) {
    return `${API_BASE}/officer/students/${encodeURIComponent(studentId)}/self-placement/company-id`;
  },

  selfPlacementSalarySlipUrl(studentId) {
    return `${API_BASE}/officer/students/${encodeURIComponent(studentId)}/self-placement/salary-slip`;
  },

  async fetchSelfPlacement(studentId) {
    const res = await api(OfficerApi.selfPlacementBase(studentId));
    return res.success ? res.data : null;
  },

  async createSelfPlacement(studentId, formData) {
    const res = await api(OfficerApi.selfPlacementBase(studentId), { method: 'POST', body: formData });
    if (!res.success) {
      toast(res.message || 'Could not record self-placement.', 'error');
      return null;
    }
    return res.data;
  },

  async approveSelfPlacement(studentId) {
    const res = await api(`${OfficerApi.selfPlacementBase(studentId)}/approve`, { method: 'POST' });
    return res.success ? res.data : null;
  },

  async rejectSelfPlacement(studentId, reason = '') {
    const res = await api(`${OfficerApi.selfPlacementBase(studentId)}/reject`, { method: 'POST', body: { reason } });
    return res.success ? res.data : null;
  },

  async fetchPendingStudents() {
    const res = await api('/officer/students/pending');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(u => AdminApi.mapUser(u));
  },

  async fetchApplications(params = {}) {
    const qs = new URLSearchParams();
    if (params.driveId) qs.set('driveId', params.driveId);
    if (params.status) qs.set('status', params.status);
    const q = qs.toString();
    const res = await api('/officer/applications' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(a => OfficerApi.mapApplication(a));
  },

  async fetchDrives() {
    const res = await api('/officer/drives');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(d => OfficerApi.mapDrive(d));
  },

  async fetchNonApplicants(driveId, params = {}) {
    const id = encodeURIComponent(String(driveId || '').trim());
    if (!id) return null;
    const qs = new URLSearchParams();
    if (params.limit) qs.set('limit', String(params.limit));
    const q = qs.toString();
    const res = await api(`/officer/drives/${id}/non-applicants` + (q ? `?${q}` : ''));
    if (!res.success || !res.data || typeof res.data !== 'object') return null;
    return res.data;
  },

  async fetchDriveExceptions(driveId) {
    const id = encodeURIComponent(String(driveId || '').trim());
    if (!id) return null;
    const res = await api(`/officer/drives/${id}/exceptions`);
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data;
  },

  async grantDriveException(driveId, payload = {}) {
    const id = encodeURIComponent(String(driveId || '').trim());
    if (!id) return null;
    const res = await api(`/officer/drives/${id}/exceptions`, {
      method: 'POST',
      body: JSON.stringify({
        registerNumber: payload.admissionNumber || payload.registerNumber || payload.studentId || '',
        admissionNumber: payload.admissionNumber || payload.registerNumber || payload.studentId || '',
        reason: payload.reason || '',
        expiresAt: payload.expiresAt || null,
      }),
    });
    if (!res.success) {
      toast(res.message || 'Could not open drive for this student.', 'error');
      return null;
    }
    toast(res.message || 'Drive opened for student.', 'success');
    return res.data || null;
  },

  async revokeDriveException(exceptionId) {
    const id = encodeURIComponent(String(exceptionId || '').trim());
    if (!id) return false;
    const res = await api(`/officer/drive-exceptions/${id}/revoke`, { method: 'POST', body: '{}' });
    if (!res.success) {
      toast(res.message || 'Could not revoke exception.', 'error');
      return false;
    }
    toast(res.message || 'Exception revoked.', 'success');
    return true;
  },

  shortlistUploadPath(driveId) {
    const id = encodeURIComponent(String(driveId || '').trim());
    const role = typeof Auth !== 'undefined' ? Auth.role() : '';
    return role === 'admin'
      ? `/admin/drives/${id}/shortlist-upload`
      : `/officer/drives/${id}/shortlist-upload`;
  },

  shortlistDocumentPath(driveId) {
    const id = encodeURIComponent(String(driveId || '').trim());
    const role = typeof Auth !== 'undefined' ? Auth.role() : '';
    return role === 'admin'
      ? `/admin/drives/${id}/shortlist-document`
      : `/officer/drives/${id}/shortlist-document`;
  },

  /**
   * Upload company shortlist document and/or import register numbers.
   * @param {string} driveId
   * @param {{ document?: File|null, csv?: File|null, csvText?: string, registerNumbers?: string }} payload
   */
  async uploadDriveShortlist(driveId, payload = {}) {
    const path = OfficerApi.shortlistUploadPath(driveId);
    if (!path.includes('/drives/') || path.endsWith('/drives/')) return null;
    const fd = new FormData();
    if (payload.document instanceof File) fd.append('document', payload.document, payload.document.name);
    if (payload.csv instanceof File) fd.append('csv', payload.csv, payload.csv.name);
    if (payload.csvText) fd.append('csvText', String(payload.csvText));
    if (payload.registerNumbers) fd.append('registerNumbers', String(payload.registerNumbers));
    const res = await api(path, { method: 'POST', body: fd });
    if (!res.success) {
      toast(res.message || 'Could not upload shortlist.', 'error');
      return null;
    }
    return { ...(res.data || {}), message: res.message || '' };
  },

  async fetchPendingResumes() {
    const res = await api('/officer/resumes/pending');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => OfficerApi.mapResumeRow(r));
  },

  async fetchResumeQueue() {
    const res = await api('/officer/resumes');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => OfficerApi.mapResumeRow(r));
  },

  mapResult(r) {
    return {
      id: OfficerApi.id(r),
      driveId: r.driveId || '',
      studentName: r.studentName || '',
      registerNumber: r.registerNumber || '',
      company: r.company || '',
      role: r.role || '',
      package: r.package || '',
      status: r.status || '',
      joiningDate: r.joiningDate || '',
    };
  },

  async fetchResults(params = {}) {
    const qs = new URLSearchParams();
    if (params.driveId) qs.set('driveId', params.driveId);
    if (params.company) qs.set('company', params.company);
    if (params.role) qs.set('role', params.role);
    if (params.status) qs.set('status', params.status);
    const q = qs.toString();
    const res = await api('/officer/results' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => OfficerApi.mapResult(r));
  },

  async fetchAnalytics() {
    const res = await api('/officer/analytics');
    return res.success ? res.data : null;
  },

  async fetchTracking(limit = 100) {
    const res = await api(`/officer/tracking?limit=${encodeURIComponent(limit)}`);
    return res.success ? res.data : null;
  },

  async fetchRecruiting() {
    const res = await api('/officer/recruiting');
    return res.success ? res.data : null;
  },

  async fetchPlacementConsole() {
    const res = await api('/officer/placement-console');
    return res.success ? res.data : null;
  },

  async fetchPlacementFilters(params = {}) {
    const qs = new URLSearchParams();
    if (params.departmentId) qs.set('departmentId', params.departmentId);
    if (params.program) qs.set('program', params.program);
    if (params.branch) qs.set('branch', params.branch);
    qs.set('studRole', params.studRole || 'all');
    const lite = params.lite === true || params.lite === 1 || params.lite === '1';
    if (lite) qs.set('lite', '1');
    const q = qs.toString();
    const cacheKey = lite
      ? ('ph_officer_placement_filters_lite_v1_' + q)
      : ('ph_officer_placement_filters_v6_' + q);
    const cacheTtl = lite && String(params.program || '').trim() ? 600000 : 300000;
    try {
      const cached = sessionStorage.getItem(cacheKey);
      if (cached) {
        const parsed = JSON.parse(cached);
        if (lite) {
          const programScoped = !!String(params.program || '').trim();
          const batches = parsed?.data?.batches;
          const programs = parsed?.data?.programs;
          const ok = programScoped
            ? Array.isArray(batches)
            : Array.isArray(programs);
          if (parsed && parsed._at && (Date.now() - parsed._at) < cacheTtl && parsed.data && ok) {
            return parsed.data;
          }
        } else {
          const depts = parsed?.data?.departments;
          const deptOk = Array.isArray(depts) && depts.length > 0;
          const deptScoped = !!String(params.departmentId || '').trim();
          const programScoped = !!String(params.program || '').trim();
          const programs = parsed?.data?.programs;
          const programsOk = !deptScoped || Array.isArray(programs);
          const batches = parsed?.data?.batches;
          const batchesOk = !programScoped || Array.isArray(batches);
          if (parsed && parsed._at && (Date.now() - parsed._at) < cacheTtl && parsed.data && deptOk && programsOk && batchesOk) {
            return parsed.data;
          }
        }
      }
    } catch (_) { /* ignore */ }
    const res = await api('/officer/placement-filters' + (q ? `?${q}` : ''));
    const data = res.success && res.data ? res.data : null;
    if (lite) {
      const programScoped = !!String(params.program || '').trim();
      const ok = programScoped
        ? Array.isArray(data?.batches)
        : Array.isArray(data?.programs);
      if (data && ok) {
        try {
          sessionStorage.setItem(cacheKey, JSON.stringify({ _at: Date.now(), data }));
        } catch (_) { /* ignore */ }
      }
      return data;
    }
    const deptScoped = !!String(params.departmentId || '').trim();
    const programScoped = !!String(params.program || '').trim();
    const programsOk = !deptScoped || Array.isArray(data?.programs);
    const batchesOk = !programScoped || Array.isArray(data?.batches);
    if (data && Array.isArray(data.departments) && data.departments.length && programsOk && batchesOk) {
      try {
        sessionStorage.setItem(cacheKey, JSON.stringify({ _at: Date.now(), data }));
      } catch (_) { /* ignore */ }
    }
    return data;
  },

  async updateStudentPlacement(studentId, body) {
    if (typeof OfficerApi.clearPlacementsCache === 'function') OfficerApi.clearPlacementsCache();
    return api(`/officer/students/${encodeURIComponent(studentId)}/placement`, {
      method: 'PUT',
      body,
    });
  },

  async deleteStudentPlacement(studentId, entryId) {
    if (typeof OfficerApi.clearPlacementsCache === 'function') OfficerApi.clearPlacementsCache();
    const query = entryId ? `?entryId=${encodeURIComponent(entryId)}` : '';
    return api(`/officer/students/${encodeURIComponent(studentId)}/placement${query}`, { method: 'DELETE' });
  },

  async addPlacementEntry(studentId, body) {
    if (typeof OfficerApi.clearPlacementsCache === 'function') OfficerApi.clearPlacementsCache();
    return api(`/officer/students/${encodeURIComponent(studentId)}/placement/entries`, {
      method: 'POST',
      body,
    });
  },

  async listPlacementEntries(studentId) {
    return api(`/officer/students/${encodeURIComponent(studentId)}/placement/entries`);
  },

  async uploadPlacementOfferLetter(studentId, formData) {
    if (typeof OfficerApi.clearPlacementsCache === 'function') OfficerApi.clearPlacementsCache();
    return api(`/officer/students/${encodeURIComponent(studentId)}/placement/offer-letter`, {
      method: 'POST',
      body: formData,
    });
  },

  async fetchOfferLetterFollowUp(params = {}) {
    const qs = new URLSearchParams();
    ['departmentId', 'batch', 'company', 'studRole', 'offerLetterStatus', 'q'].forEach((k) => {
      if (params[k]) qs.set(k, params[k]);
    });
    const q = qs.toString();
    const res = await api('/officer/offer-letter-followup' + (q ? `?${q}` : ''));
    return res.success ? res.data : null;
  },

  async recordOfferLetterFollowUp(studentId, payload) {
    return api(`/officer/students/${encodeURIComponent(studentId)}/offer-letter-followup`, {
      method: 'PUT',
      body: payload,
    });
  },

  async recordOfferLetterException(studentId, payload) {
    return api(`/officer/students/${encodeURIComponent(studentId)}/offer-letter-exception`, {
      method: 'PUT',
      body: payload,
    });
  },

  async fetchPlacementsHigherEducation(params = {}) {
    const qs = new URLSearchParams();
    ['departmentId', 'program', 'branch', 'batch', 'type', 'q'].forEach(k => {
      if (params[k]) qs.set(k, params[k]);
    });
    qs.set('studRole', params.studRole || 'all');
    qs.set('omitFilters', params.omitFilters !== false ? '1' : '0');
    const q = qs.toString();
    const cacheKey = 'ph_officer_placements_v17_' + q;
    try {
      const cached = sessionStorage.getItem(cacheKey);
      if (cached) {
        const parsed = JSON.parse(cached);
        if (parsed && parsed._at && (Date.now() - parsed._at) < 180000 && parsed.data) {
          return parsed.data;
        }
      }
    } catch (_) { /* ignore */ }
    OfficerApi._lastPlacementsFetchError = '';
    const res = await api('/officer/placements-higher-education' + (q ? `?${q}` : ''));
    if (res.success && res.data) {
      try {
        sessionStorage.setItem(cacheKey, JSON.stringify({ _at: Date.now(), data: res.data }));
      } catch (_) { /* ignore quota */ }
      return res.data;
    }
    OfficerApi._lastPlacementsFetchError = res?.message || 'Request failed';
    return null;
  },

  clearPlacementsCache() {
    try {
      const keys = [];
      for (let i = 0; i < sessionStorage.length; i++) {
        const k = sessionStorage.key(i);
        if (k && (k.startsWith('ph_officer_placements') || k.startsWith('ph_officer_placement_filters'))) {
          keys.push(k);
        }
      }
      keys.forEach(k => sessionStorage.removeItem(k));
    } catch (_) { /* ignore */ }
  },

  async fetchExtendedAnalytics() {
    const res = await api('/analytics/extended');
    return res.success ? res.data : null;
  },

  async fetchDepartmentStaffForPo() {
    const res = await api('/officer/department-staff');
    return res.success ? res.data : null;
  },

  async fetchDepartmentPlacementOfficer() {
    const res = await api('/officer/department-placement-officer');
    return res.success ? res.data : null;
  },

  async assignDepartmentPlacementOfficer(userId) {
    const uid = String(userId || '').trim();
    const res = await api('/officer/department-placement-officer', {
      method: 'PUT',
      body: uid ? { userId: uid } : {},
    });
    return res;
  },

  async assignDepartmentPlacementOfficers(userIds) {
    const ids = (Array.isArray(userIds) ? userIds : [])
      .map((id) => String(id || '').trim())
      .filter(Boolean);
    if (!ids.length) {
      return { success: false, message: 'Select at least one staff member.' };
    }
    const body = ids.length === 1 ? { userId: ids[0] } : { userIds: ids };
    const res = await api('/officer/department-placement-officer', {
      method: 'PUT',
      body,
    });
    return res;
  },

  async unassignDepartmentPlacementOfficer(userId) {
    const uid = String(userId || '').trim();
    const res = await api(
      '/officer/department-placement-officer'
        + (uid ? `?userId=${encodeURIComponent(uid)}` : ''),
      { method: 'DELETE', body: uid ? { userId: uid } : undefined }
    );
    return res;
  },

  mapVolunteerRow(row) {
    if (!row) return null;
    return {
      id: OfficerApi.id(row),
      studentId: row.studentId || '',
      userId: row.userId || null,
      name: row.name || '',
      registerNumber: row.registerNumber || '',
      email: row.email || '',
      classBatch: row.classBatch || '',
      departmentId: row.departmentId || '',
      departmentName: row.departmentName || '',
      departmentCode: row.departmentCode || '',
      assignedBy: row.assignedBy || '',
      assignedByName: row.assignedByName || '',
      assignedAt: row.assignedAt || '',
      academicYear: row.academicYear || '',
      notes: row.notes || '',
      status: row.status || 'active',
      offerLetterStatus: row.offerLetterStatus || 'draft',
      offerLetterPublishedAt: row.offerLetterPublishedAt || '',
    };
  },

  async fetchVolunteers() {
    const res = await api('/officer/volunteers');
    if (!res?.success) return null;
    const rows = Array.isArray(res.data) ? res.data : [];
    return rows.map(r => OfficerApi.mapVolunteerRow(r)).filter(Boolean);
  },

  async assignVolunteer(studentId, notes = '') {
    return api('/officer/volunteers', {
      method: 'POST',
      body: { studentId, notes: notes || undefined },
    });
  },

  async removeVolunteer(assignmentId) {
    return api(`/officer/volunteers/${encodeURIComponent(assignmentId)}`, { method: 'DELETE' });
  },

  async fetchVolunteerOfferLetter(assignmentId) {
    const res = await api(`/officer/volunteers/${encodeURIComponent(assignmentId)}/offer-letter`);
    return res?.success ? res.data : null;
  },

  async saveVolunteerOfferLetter(assignmentId, payload) {
    return api(`/officer/volunteers/${encodeURIComponent(assignmentId)}/offer-letter`, {
      method: 'PUT',
      body: payload,
    });
  },

  async publishVolunteerOfferLetter(assignmentId, payload = {}) {
    return api(`/officer/volunteers/${encodeURIComponent(assignmentId)}/offer-letter/publish`, {
      method: 'POST',
      body: payload,
    });
  },
};
