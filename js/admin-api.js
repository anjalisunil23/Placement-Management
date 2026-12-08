/**
 * Admin API helpers — maps backend responses to UI shapes used by admin pages.
 */
const AdminApi = {
  id(doc) { return doc?.id || doc?._id || ''; },

  profileStudentId(row) {
    for (const c of [row?.studentId, row?._id, row?.id]) {
      const s = String(c || '').trim();
      if (/^[a-f\d]{24}$/i.test(s)) return s;
    }
    return String(row?.studentId || row?._id || '').trim();
  },

  mapUser(u) {
    if (!u) return null;
    return {
      id: this.id(u),
      name: u.name || '',
      email: u.email || '',
      role: u.role || '',
      status: u.approved ? 'approved' : (u.status === 'pending' ? 'pending' : (u.status || 'pending')),
      blocked: u.status === 'blocked',
      department: u.department || u.departmentName || '',
      departmentId: u.departmentId || '',
      designation: u.designation || '',
      fromStaff: !!u.fromStaff,
      company: u.company || u.companyName || '',
      alumniRole: u.alumniRole || '',
      companyName: u.companyName || '',
      category: u.category || '',
      tier: u.tier || '',
      associationStatus: u.associationStatus || '',
      contactPerson: u.contactPerson || u.name || '',
      phone: u.phone || '',
      registerNumber: u.registerNumber || '',
      cgpa: u.cgpa ?? u.academic?.cgpa ?? null,
      placementStatus: u.placementStatus || (u.placed ? 'placed' : 'registered'),
      chancesUsed: u.chancesUsed ?? u.placementChances?.used ?? 0,
      chancesMax: u.chancesMax ?? u.placementChances?.remaining ?? 5,
      resumeStatus: u.resumeStatus || (u.resume?.verified ? 'approved' : 'pending'),
      classBatch: u.classBatch || '',
    };
  },

  mapStudentRow(row) {
    const u = row.user || {};
    const dept = row.department || {};
    const chances = row.placementChances || {};
    const academic = row.academic || {};
    const personal = row.personal || {};
    const photo = row.photo || {};
    const resume = row.resume || {};
    const email = u.email || '';
    const isCollege = /@(students\.)?amaljyothi\.ac\.in$/i.test(email) || /\.ajce\.in$/i.test(email);
    const selfPlacement = row.selfPlacement && typeof row.selfPlacement === 'object' ? row.selfPlacement : null;
    const isPlaced = !!row.placed;
    const photoUrl = row.photoUrl || u.photoUrl || row.photo?.url || u.photo?.url || '';
    let placementStatus = 'registered';
    if (isPlaced) placementStatus = 'placed';
    else if (selfPlacement?.status === 'pending') placementStatus = 'pending_placement';
    const studentId = this.profileStudentId(row) || this.id(row);
    // Only treat as a login account when the nested user document is present.
    // Orphan student.userId values (missing users row) must not enable approve/block/delete.
    const nestedUserId = this.id(u);
    const userId = nestedUserId || null;
    const hasLogin = !!(userId && /^[a-f\d]{24}$/i.test(userId));
    return {
      // Prefer login user id for approve/block/delete; keep profile id separately.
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
      cgpa: academic.cgpa ?? null,
      marks10th: academic.marks10th ?? null,
      marks12th: academic.marks12th ?? academic.ugMarks ?? null,
      ugMarks: academic.ugMarks ?? academic.marks12th ?? null,
      backlogs: academic.backlogs ?? 0,
      photoUrl: row.photoUrl || photo.url || u.photoUrl || u.photo?.url || '',
      photo: row.photo || u.photo || null,
      status: !hasLogin ? 'no_login' : (u.approved ? 'approved' : 'pending'),
      blocked: hasLogin && u.status === 'blocked',
      placed: isPlaced,
      selfPlacement,
      placementStatus,
      placementCompany: row.placementCompany || row.placement?.company || row.placement?.companyName || '',
      placementRole: row.placementRole || row.placement?.role || row.placement?.jobRole || '',
      placementPackage: row.placementPackage || row.placement?.package || row.placement?.ctc || row.placement?.salary || '',
      placedAt: row.placedAt || row.placement?.placedAt || row.placement?.date || '',
      chancesUsed: chances.used ?? 0,
      chancesMax: (chances.used ?? 0) + (chances.remaining ?? 0),
      resumeStatus: resume.verified ? 'approved' : (resume.path ? 'pending' : 'none'),
      policyAccepted: !!(row.policyAccepted),
      policyAcceptedAt: row.policyAcceptedAt || '',
      policyRegistrationRequired: row.policyRegistrationRequired === true,
      placementPolicyAccepted: row.placementPolicyAccepted === true,
      internshipPolicyAccepted: row.internshipPolicyAccepted === true,
      studRole: row.studRole || row.stud_role || '',
      stud_role: row.stud_role || row.studRole || '',
      registrationStatus: row.registrationStatus || '',
    };
  },

  mapRecommendation(r) {
    return {
      id: this.id(r),
      companyName: r.companyName || '',
      companyWebsite: r.companyWebsite || '',
      hrName: r.hrName || r.contact?.name || '',
      hrEmail: r.hrEmail || r.contact?.email || '',
      contactNumber: r.contactNumber || r.contact?.phone || '',
      contactRole: r.contactRole || r.contact?.role || '',
      staffName: r.staffName || '',
      staffEmail: r.staffEmail || '',
      submittedAt: r.submittedAt || r.createdAt || '',
      status: r.status || 'pending',
      reason: r.reason || '',
      adminComments: r.adminComments || '',
    };
  },

  mapAlumniReferral(r) {
    const raw = String(r.status || 'pending').toLowerCase();
    const status = raw === 'submitted' ? 'pending' : raw === 'in_review' ? 'contacted' : raw === 'accepted' ? 'registered' : raw;
    return {
      id: this.id(r),
      companyName: r.companyName || r.jobTitle || '',
      companyWebsite: r.companyWebsite || r.link || '',
      hrName: r.hrName || r.contact?.name || '',
      hrEmail: r.hrEmail || r.contact?.email || '',
      contactNumber: r.contactNumber || r.contact?.phone || '',
      contactRole: r.contactRole || r.contact?.role || '',
      alumniName: r.alumniName || '',
      alumniEmail: r.alumniEmail || '',
      submittedAt: r.submittedAt || r.createdAt || '',
      status,
      adminComments: r.adminComments || '',
    };
  },

  mapCompany(c) {
    const contacts = Array.isArray(c.contacts)
      ? c.contacts
      : (c.contacts && typeof c.contacts === 'object' ? [c.contacts] : []);
    const contact = contacts[0] || {};
    const userId = String(c.userId || '');
    const companyId = this.id(c);
    const hasLogin = !!userId;
    const hrName = contact.name || c.hrName || c.contactPerson || c.name || '';
    const hrEmail = contact.email || c.hrEmail || (hasLogin ? c.email : '') || '';
    const contactNumber = contact.phone || c.contactNumber || c.phone || '';
    return {
      id: userId || companyId,
      userId: userId || null,
      companyId,
      hasLogin,
      loginEmail: c.loginEmail || (hasLogin ? c.email : '') || '',
      companyName: c.companyName || '',
      companyWebsite: c.website || c.companyWebsite || '',
      logoUrl: c.logo?.url || c.logoUrl || '',
      hrName,
      hrEmail,
      contactNumber,
      category: c.category || '',
      tier: c.tier || '',
      registeredAt: c.createdAt || '',
      associationStatus: c.associationStatus || '',
      name: hrName || c.companyName || '',
      email: hrEmail,
      contactPerson: hrName,
      phone: contactNumber,
      status: c.associationStatus === 'active' ? 'approved' : 'pending',
      blocked: false,
      role: 'company',
    };
  },

  mergeCompanyUser(user, company) {
    if (!user) return company;
    if (!company) return { ...user, role: 'company', hasLogin: true, companyId: null };
    return {
      ...company,
      id: user.id,
      userId: user.id,
      companyId: company.companyId || company.id,
      hasLogin: true,
      name: user.name || company.name,
      email: user.email || company.email,
      contactPerson: user.name || company.contactPerson,
      status: user.status,
      blocked: user.blocked,
    };
  },

  mapBlacklistRow(row) {
    const student = row.student || {};
    const user = row.user || {};
    return {
      id: this.id(row),
      studentId: this.id(student),
      studentName: user.name || '',
      registerNumber: student.registerNumber || '',
      reason: row.reason || '',
      addedAt: row.createdAt || '',
      active: !row.removedAt,
    };
  },

  mapResumeRow(r) {
    const id = this.id(r);
    const applicationId = r.applicationId ?? null;
    const studentId = r.studentId || '';
    const resumeBase = (typeof Auth !== 'undefined' && Auth.role() === 'placement_officer')
      ? '/officer'
      : '/admin';
    const hasResume = r.hasResume === true || !!(r.resumePath || r.fileName || r.resumeFileName);
    let resumeUrl = '';
    if (hasResume && (applicationId || studentId)) {
      resumeUrl = applicationId
        ? `${API_BASE}${resumeBase}/applications/${encodeURIComponent(applicationId)}/resume`
        : `${API_BASE}${resumeBase}/students/${encodeURIComponent(studentId)}/resume`;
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
    const id = this.id(a);
    const resumeBase = (typeof Auth !== 'undefined' && Auth.role() === 'placement_officer')
      ? '/officer/applications/'
      : '/admin/applications/';
    const hasResume = !!(a.hasResume || a.resumePath || a.resumeFileName);
    const certificates = (Array.isArray(a.certificates) ? a.certificates : []).map((c, i) => {
      const index = Number.isFinite(Number(c.index)) ? Number(c.index) : i;
      return {
        index,
        fileName: c.fileName || '',
        label: c.label || c.fileName || `Certificate ${index + 1}`,
        url: `${API_BASE}${resumeBase}${encodeURIComponent(id)}/certificates/${encodeURIComponent(index)}`,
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
      resumeUrl: hasResume ? `${API_BASE}${resumeBase}${encodeURIComponent(id)}/resume` : '',
      certificates,
      certificateCount: certificates.length || Number(a.certificateCount || 0),
      customAnswers: Array.isArray(a.customAnswers) ? a.customAnswers : [],
      applicantDob: a.applicantDob || '',
      applicantAge: a.applicantAge ?? null,
      roundOutcomes: Array.isArray(a.roundOutcomes) ? a.roundOutcomes : [],
    };
  },

  mapRule(r) {
    if (!r) return {};
    return {
      minCgpa: r.minCgpa ?? 7.5,
      maxBacklog: r.maxBacklogs ?? r.maxBacklog ?? 0,
      maxPlacementChances: r.placementChances ?? r.maxPlacementChances ?? 5,
      blockPlacedStudents: r.blockPlacedStudents !== false,
      allowPlacedForSelectedDrives: !!r.allowPlacedForSelectedDrives,
      placementPolicy: r.eligibilityCriteria || r.placementPolicy || '',
      policyVersion: r.policyVersion || 'v1.0',
      updatedAt: r.updatedAt || r.createdAt || '',
    };
  },

  mapDepartment(d) {
    return {
      id: this.id(d),
      name: d.name || '',
      code: d.code || '',
      aesId: d.aesId || '',
      placementOfficer: d.placementOfficer || null,
      hasOfficer: !!d.hasOfficer,
    };
  },

  async fetchUsers() {
    const res = await api('/admin/users');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(u => this.mapUser(u));
  },

  async bulkDeleteUsers(items) {
    const rows = Array.isArray(items) ? items : [];
    return api('/admin/users/bulk-delete', {
      method: 'POST',
      body: { items: rows },
    });
  },

  async fetchStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  /** User Management → Students tab (all campus student login accounts). */
  async fetchRegisteredStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students/registered' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  async fetchFinalYearStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students/allfinal-year' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  async fetchCampusAesDirectorySyncMeta() {
    const res = await api('/admin/students/aes-directory-sync');
    if (!res.success || !res.data) return null;
    return res.data;
  },

  async syncCampusStudentsFromAes() {
    const res = await api('/admin/students/aes-directory-sync', { method: 'POST' });
    if (!res.success) {
      toast(res.message || 'Could not sync students from AES.', 'error');
      return null;
    }
    return res.data;
  },

  async fetchPlacedStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students/placed' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  async fetchAlumniStudents(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students/alumni' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  async fetchPendingSelfPlacements(params = {}) {
    const qs = new URLSearchParams();
    if (params.q) qs.set('q', params.q);
    const q = qs.toString();
    const res = await api('/admin/students/self-placement/pending' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(s => this.mapStudentRow(s));
  },

  async fetchStudentProfile(studentId, registerNumber = '') {
    const qs = registerNumber ? `?registerNumber=${encodeURIComponent(registerNumber)}` : '';
    const res = await api(`/admin/students/${encodeURIComponent(studentId)}/profile${qs}`);
    return res.success && res.data ? res.data : null;
  },

  async fetchStudentPipeline(studentId) {
    const res = await api(`/admin/students/${encodeURIComponent(studentId)}/pipeline`);
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data;
  },

  selfPlacementBase(studentId) {
    return `/admin/students/${encodeURIComponent(studentId)}/self-placement`;
  },

  selfPlacementOfferLetterUrl(studentId) {
    return `${API_BASE}/admin/students/${encodeURIComponent(studentId)}/self-placement/offer-letter`;
  },

  selfPlacementCompanyIdUrl(studentId) {
    return `${API_BASE}/admin/students/${encodeURIComponent(studentId)}/self-placement/company-id`;
  },

  selfPlacementSalarySlipUrl(studentId) {
    return `${API_BASE}/admin/students/${encodeURIComponent(studentId)}/self-placement/salary-slip`;
  },

  async fetchSelfPlacement(studentId) {
    const res = await api(this.selfPlacementBase(studentId));
    return res.success ? res.data : null;
  },

  async createSelfPlacement(studentId, formData) {
    const res = await api(this.selfPlacementBase(studentId), { method: 'POST', body: formData });
    if (!res.success) {
      toast(res.message || 'Could not record self-placement.', 'error');
      return null;
    }
    return res.data;
  },

  async approveSelfPlacement(studentId) {
    const res = await api(`${this.selfPlacementBase(studentId)}/approve`, { method: 'POST' });
    return res.success ? res.data : null;
  },

  async rejectSelfPlacement(studentId, reason = '') {
    const res = await api(`${this.selfPlacementBase(studentId)}/reject`, { method: 'POST', body: { reason } });
    return res.success ? res.data : null;
  },

  async fetchCompanies() {
    const res = await api('/admin/companies');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(c => this.mapCompany(c));
  },

  async updateCompany(companyId, payload) {
    const res = await api(`/admin/companies/${encodeURIComponent(companyId)}`, {
      method: 'PUT',
      body: payload,
    });
    if (!res.success) {
      toast(res.message || 'Could not update company.', 'error');
      return null;
    }
    return res.data || {};
  },

  async fetchRecommendations() {
    const res = await api('/admin/recommendations');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapRecommendation(r));
  },

  async updateRecommendation(id, payload) {
    const res = await api(`/admin/recommendations/${encodeURIComponent(id)}`, { method: 'PUT', body: payload });
    return res.success;
  },

  async deleteRecommendation(id) {
    const res = await api(`/admin/recommendations/${encodeURIComponent(id)}`, { method: 'DELETE' });
    return res.success;
  },

  async fetchAlumniReferrals() {
    const res = await api('/admin/alumni-referrals');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapAlumniReferral(r));
  },

  async updateAlumniReferral(id, payload) {
    const res = await api(`/admin/alumni-referrals/${encodeURIComponent(id)}`, { method: 'PUT', body: payload });
    return res.success;
  },

  async deleteAlumniReferral(id) {
    const res = await api(`/admin/alumni-referrals/${encodeURIComponent(id)}`, { method: 'DELETE' });
    return res.success;
  },

  async fetchBlacklist() {
    const res = await api('/admin/blacklist');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapBlacklistRow(r));
  },

  async fetchApplications(params = {}) {
    const qs = new URLSearchParams();
    if (params.driveId) qs.set('driveId', params.driveId);
    if (params.status) qs.set('status', params.status);
    const q = qs.toString();
    const res = await api('/admin/applications' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(a => this.mapApplication(a));
  },

  async clearAllJobPosts() {
    return api('/admin/job-posts', { method: 'DELETE' });
  },

  async clearAllSystemNotifications() {
    return api('/admin/notifications', { method: 'DELETE' });
  },

  async clearAllPlacementNews() {
    return api('/admin/placement-news', { method: 'DELETE' });
  },

  async clearAllSuccessStories() {
    return api('/admin/success-stories', { method: 'DELETE' });
  },

  mapResult(r) {
    return {
      id: this.id(r),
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
    const res = await api('/admin/results' + (q ? `?${q}` : ''));
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapResult(r));
  },

  async fetchPendingResumes() {
    const res = await api('/admin/resumes/pending');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapResumeRow(r));
  },

  async fetchResumeQueue() {
    const res = await api('/admin/resumes');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(r => this.mapResumeRow(r));
  },

  async fetchDepartments() {
    const res = await api('/admin/departments');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(d => this.mapDepartment(d));
  },

  async fetchActiveRule() {
    const res = await api('/admin/rules/active');
    if (!res.success) return null;
    return this.mapRule(res.data);
  },

  mapDrive(d) {
    if (typeof OfficerApi !== 'undefined') return OfficerApi.mapDrive(d);
    const statusMap = { scheduled: 'Open', ongoing: 'Ongoing', completed: 'Completed', closed: 'Closed' };
    const status = statusMap[(d.status || '').toLowerCase()] || d.status || 'Open';
    return {
      id: this.id(d),
      company: d.companyName || d.company || '',
      companyId: d.companyId || '',
      role: d.title || '',
      title: d.title || '',
      type: d.type || 'pooled',
      date: d.date || '',
      time: d.time || '',
      branches: Array.isArray(d.branches) ? d.branches.join(', ') : (d.branches || ''),
      tier: d.tier || 'Tier 2',
      status,
      statusCls: { Open: 'success', Ongoing: 'info', Completed: 'primary', Closed: 'muted' }[status] || 'muted',
      applied: d.applied ?? 0,
      profile: d.profile || 'General',
    };
  },

  async fetchDashboard(opts = {}) {
    const qs = opts.lite ? '?lite=1' : '';
    const res = await api('/admin/dashboard' + qs);
    return res.success ? res.data : null;
  },

  async fetchDrives() {
    const res = await api('/admin/drives');
    if (!res.success || !Array.isArray(res.data)) return null;
    return res.data.map(d => this.mapDrive(d));
  },

  async fetchTracking(limit = 100) {
    const res = await api(`/admin/tracking?limit=${encodeURIComponent(limit)}`);
    return res.success ? res.data : null;
  },

  async fetchRecruiting() {
    const res = await api('/admin/recruiting');
    return res.success ? res.data : null;
  },

  async fetchPlacementConsole() {
    const res = await api('/admin/placement-console');
    return res.success ? res.data : null;
  },

  async fetchExtendedAnalytics() {
    const res = await api('/admin/analytics/extended');
    return res.success ? res.data : null;
  },

  mapVolunteerRow(row) {
    if (!row) return null;
    return {
      id: this.id(row),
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

  async fetchVolunteers(departmentId = '') {
    const qs = departmentId ? `?departmentId=${encodeURIComponent(departmentId)}` : '';
    const res = await api('/admin/volunteers' + qs);
    if (!res?.success) return null;
    const rows = Array.isArray(res.data) ? res.data : [];
    return rows.map(r => this.mapVolunteerRow(r)).filter(Boolean);
  },

  async assignVolunteer(studentId, notes = '') {
    return api('/admin/volunteers', {
      method: 'POST',
      body: { studentId, notes: notes || undefined },
    });
  },

  async removeVolunteer(assignmentId) {
    return api(`/admin/volunteers/${encodeURIComponent(assignmentId)}`, { method: 'DELETE' });
  },

  async fetchVolunteerOfferLetter(assignmentId) {
    const res = await api(`/admin/volunteers/${encodeURIComponent(assignmentId)}/offer-letter`);
    return res?.success ? res.data : null;
  },

  async saveVolunteerOfferLetter(assignmentId, payload) {
    return api(`/admin/volunteers/${encodeURIComponent(assignmentId)}/offer-letter`, {
      method: 'PUT',
      body: payload,
    });
  },

  async publishVolunteerOfferLetter(assignmentId, payload = {}) {
    return api(`/admin/volunteers/${encodeURIComponent(assignmentId)}/offer-letter/publish`, {
      method: 'POST',
      body: payload,
    });
  },
};

const ReportCenter = {
  async list() {
    const res = await api('/admin/reports', { skipAuthRedirect: true });
    return res.success && Array.isArray(res.data) ? res.data : [];
  },

  async generate(type, opts = {}) {
    return api(`/admin/reports/${encodeURIComponent(type)}`, {
      method: 'POST',
      body: opts,
      skipAuthRedirect: true,
    });
  },

  downloadHref(downloadUrl) {
    if (!downloadUrl) return '#';
    if (downloadUrl.startsWith('http')) return downloadUrl;
    return downloadUrl.startsWith('/') ? downloadUrl : `/${downloadUrl}`;
  },

  downloadApiPath(downloadUrl) {
    const href = this.downloadHref(downloadUrl);
    if (href.startsWith('/backend/api/')) return href.slice('/backend/api'.length);
    if (href.startsWith('/api/')) return href.slice('/api'.length);
    return href;
  },

  _xlsxLoadPromise: null,

  async ensureXlsx() {
    if (typeof window !== 'undefined' && window.XLSX) return window.XLSX;
    if (!this._xlsxLoadPromise) {
      this._xlsxLoadPromise = new Promise((resolve, reject) => {
        const id = 'rc-xlsx-js';
        const existing = document.getElementById(id);
        if (existing) {
          if (window.XLSX) {
            resolve(window.XLSX);
            return;
          }
          existing.addEventListener('load', () => resolve(window.XLSX));
          existing.addEventListener('error', () => reject(new Error('Could not load Excel preview library.')));
          return;
        }
        const script = document.createElement('script');
        script.id = id;
        script.src = 'https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js';
        script.async = true;
        script.onload = () => resolve(window.XLSX);
        script.onerror = () => reject(new Error('Could not load Excel preview library.'));
        document.head.appendChild(script);
      }).catch((err) => {
        this._xlsxLoadPromise = null;
        throw err;
      });
    }
    return this._xlsxLoadPromise;
  },

  async fetchFileBuffer(downloadUrl) {
    const apiPath = this.downloadApiPath(downloadUrl);
    if (!apiPath || apiPath === '#') {
      throw new Error('Download link missing.');
    }
    const headers = { Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,*/*' };
    const token = Auth.token();
    if (token && token !== 'session' && !String(token).startsWith('demo-token')) {
      headers.Authorization = `Bearer ${token}`;
    }
    const res = await fetch(API_BASE + apiPath, {
      method: 'GET',
      headers,
      credentials: 'include',
      cache: 'no-store',
    });
    const buffer = await res.arrayBuffer();
    const bytes = new Uint8Array(buffer);
    if (!res.ok) {
      let message = `Could not download report (${res.status}).`;
      try {
        const json = JSON.parse(new TextDecoder().decode(bytes));
        if (json?.message) message = json.message;
      } catch { /* not JSON */ }
      throw new Error(message);
    }
    if (bytes.length >= 1 && bytes[0] === 0x7b) {
      let parsed = null;
      try {
        parsed = JSON.parse(new TextDecoder().decode(bytes));
      } catch { /* binary that happens to start with '{' */ }
      if (parsed && typeof parsed === 'object' && (parsed.success === false || parsed.message)) {
        throw new Error(parsed.message || 'Report file not found.');
      }
    }
    const contentType = String(res.headers.get('content-type') || '').toLowerCase();
    if (contentType.includes('json') || contentType.includes('text/html')) {
      throw new Error('Report download returned an invalid file. Try generating again.');
    }
    const mime = contentType || 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    return {
      buffer,
      blob: new Blob([buffer], { type: mime }),
      contentType: mime,
    };
  },

  async buildPreview(buffer, opts = {}) {
    const maxRows = Number(opts.maxRows) > 0 ? Number(opts.maxRows) : 150;
    const XLSX = await this.ensureXlsx();
    const wb = XLSX.read(buffer, { type: 'array', cellDates: true });
    const sheetName = wb.SheetNames[0] || 'Sheet1';
    const ws = wb.Sheets[sheetName];
    if (!ws || !ws['!ref']) {
      throw new Error('Report has no previewable sheet.');
    }
    const fullRange = XLSX.utils.decode_range(ws['!ref']);
    const totalRows = Math.max(0, fullRange.e.r - fullRange.s.r);
    const previewEndRow = Math.min(fullRange.e.r, fullRange.s.r + maxRows);
    const previewRange = {
      s: fullRange.s,
      e: { c: fullRange.e.c, r: previewEndRow },
    };
    const previewWs = { ...ws, '!ref': XLSX.utils.encode_range(previewRange) };
    const html = XLSX.utils.sheet_to_html(previewWs, { id: 'reportPreviewTable', editable: false });
    return {
      html,
      sheetName,
      sheetCount: wb.SheetNames.length,
      totalRows,
      previewRows: Math.max(0, previewEndRow - fullRange.s.r),
      truncated: previewEndRow < fullRange.e.r,
    };
  },

  async downloadFile(downloadUrl, fallbackName = 'report.xlsx') {
    const { blob } = await this.fetchFileBuffer(downloadUrl);
    const objectUrl = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = objectUrl;
    a.download = fallbackName;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(objectUrl);
  },

  formatLabel(fmt) {
    const f = String(fmt || 'xlsx').toLowerCase();
    if (f === 'xlsx' || f === 'excel' || f === 'xls') return 'Excel';
    return 'Excel';
  },

  typeLabel(type) {
    const map = {
      student: 'Student Placement Status',
      department: 'Department Placement',
      company: 'Company Recruitment',
      applicants: 'Company Applicants',
      monthly: 'Monthly Placement',
      annual: 'Annual Placement',
      selection: 'Selection Count',
    };
    return map[type] || type;
  },
};
