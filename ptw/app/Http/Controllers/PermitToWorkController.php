<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PermitToWork;
use App\Models\User;
use App\Models\Area;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Mail\PermitApprovalRequest;
use App\Mail\PermitApprovalResult;
use App\Mail\PermitExtensionRequest;
use PDF;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class PermitToWorkController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // Update expired permits before displaying list
        PermitToWork::updateExpiredPermits();
        
        $query = PermitToWork::with(['user', 'permitIssuer', 'authorizer', 'receiver', 'methodStatement']);
        
        // Contractors can only see permits from their company
        $currentUser = auth()->user();
        if ($currentUser->role === 'contractor' && $currentUser->company_id) {
            // Get the company name from the contractor's company
            $companyName = $currentUser->company->company_name ?? null;
            if ($companyName) {
                $query->where('receiver_company_name', $companyName);
            }
        }
        
        // Filter by status
        if ($request->filled('status')) {
            $status = $request->get('status');
            if ($status === 'pending') {
                $query->where('status', 'pending_approval');
            } else {
                $query->where('status', $status);
            }
        }
        
        // Search by work title, location, permit number, or creator name
        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function($q) use ($search) {
                $q->where('work_title', 'like', '%' . $search . '%')
                  ->orWhere('work_location', 'like', '%' . $search . '%')
                  ->orWhere('permit_number', 'like', '%' . $search . '%')
                  ->orWhere('department', 'like', '%' . $search . '%')
                  ->orWhereHas('permitIssuer', function($q) use ($search) {
                      $q->where('name', 'like', '%' . $search . '%');
                  });
            });
        }

        // Filter by work date range (show permits active during this period)
        if ($request->filled('date_from')) {
            // Permit end_date must be >= date_from (permit still active on or after filter start)
            $query->whereDate('end_date', '>=', $request->get('date_from'));
        }
        if ($request->filled('date_to')) {
            // Permit start_date must be <= date_to (permit already started before filter end)
            $query->whereDate('start_date', '<=', $request->get('date_to'));
        }

        // Get companies for dropdown based on current filters (before company filter is applied)
        $companiesQuery = clone $query;
        $companies = $companiesQuery->whereNotNull('receiver_company_name')
            ->where('receiver_company_name', '!=', '')
            ->distinct()
            ->pluck('receiver_company_name')
            ->sort()
            ->values();

        // Filter by company
        if ($request->filled('company')) {
            $query->where('receiver_company_name', $request->get('company'));
        }

        // Filter by area
        if ($request->filled('area')) {
            $query->where('area_id', $request->get('area'));
        }

        // Get areas for dropdown
        $areas = Area::where('is_active', true)->orderBy('name')->get();

        $permits = $query->withCount([
            'inspections',
            'inspections as inspections_today_count' => function ($q) {
                $q->whereDate('created_at', today());
            }
        ])->latest()->paginate(15)->withQueryString();

        return view('permits.index', compact('permits', 'companies', 'areas'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        // Contractors cannot create permits
        if (auth()->user()->role === 'contractor') {
            abort(403, 'Contractors are not allowed to create permits.');
        }
        
        $users = User::where('role', '!=', 'contractor')->get();
        $contractors = User::where('role', 'contractor')->with('company')->get();
        $bekaertUsers = User::where('role', 'bekaert')->select('id', 'name', 'email')->orderBy('name')->get();
        $areas = Area::where('is_active', true)->orderBy('name')->get();
        return view('permits.create', compact('users', 'contractors', 'bekaertUsers', 'areas'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        // Contractors cannot create permits
        if (auth()->user()->role === 'contractor') {
            abort(403, 'Contractors are not allowed to create permits.');
        }
        
        $validated = $request->validate([
            'work_title' => 'nullable|string|max:255',
            'department' => 'required|string|max:255', 
            'area_id' => 'nullable|exists:areas,id',
            'location' => 'nullable|string|max:255',
            'work_location' => 'required|string|max:255',
            'location_owner_id' => 'nullable|exists:users,id',
            'equipment_tools' => 'required|string',
            'work_area_photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'work_description' => 'nullable|string',
            'responsible_person' => 'required|string|max:255',
            'responsible_person_email' => 'nullable|email|max:255',
            'receiver_name' => 'nullable|string|max:255',
            'receiver_email' => 'nullable|email|max:255',
            'receiver_company_name' => 'nullable|string|max:255',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => ['required', 'date', 'after_or_equal:start_date', function($attribute, $value, $fail) use ($request) {
                if ($request->start_date && $value) {
                    $start = new \DateTime($request->start_date);
                    $end = new \DateTime($value);
                    if ($start->diff($end)->days > 60) {
                        $fail('Tanggal selesai tidak boleh lebih dari 60 hari setelah tanggal mulai.');
                    }
                }
            }],
            'authorizer_id' => 'nullable|exists:users,id',
            'risk_method_assessment' => 'nullable|in:ya,tidak',
            'chemical_usage_storage' => 'nullable|in:ya,tidak',
            'equipment_condition' => 'nullable|in:ya,tidak',
            'asbestos_presence' => 'nullable|in:ya,tidak',
            'atex_area' => 'nullable|in:ya,tidak',
            'gas_storage_area' => 'nullable|in:ya,tidak',
        ]);

        // Generate unique permit number
        $validated['permit_number'] = $this->generateUniquePermitNumber();
        
        $validated['permit_issuer_id'] = Auth::id();
        $validated['responsible_person_email'] = Auth::user()->email;
        $validated['work_at_heights'] = $request->boolean('work_at_heights');
        $validated['hot_work'] = $request->boolean('hot_work');
        $validated['loto_isolation'] = $request->boolean('loto_isolation');
        $validated['line_breaking'] = $request->boolean('line_breaking');
        $validated['excavation'] = $request->boolean('excavation');
        $validated['confined_spaces'] = $request->boolean('confined_spaces');
        $validated['explosive_atmosphere'] = $request->boolean('explosive_atmosphere');
        $validated['location_owner_as_approver'] = $request->boolean('location_owner_as_approver');
        $validated['form_y_n'] = $request->form_y_n;
        $validated['form_detail'] = $request->form_detail;

        // Handle work area photo upload
        if ($request->hasFile('work_area_photo')) {
            $photo = $request->file('work_area_photo');
            $filename = 'work_area_' . time() . '_' . uniqid() . '.' . $photo->getClientOriginalExtension();
            $path = $photo->storeAs('work_area_photos', $filename, 'public');
            $validated['work_area_photo'] = $path;
        }

        $validated['created_via'] = $this->detectDevice($request);
        $permit = PermitToWork::create($validated);

        // Check if user wants to submit for approval immediately
        if ($request->has('submit_for_approval')) {
            $permit->update([
                'status' => 'pending_approval',
                'issued_at' => now(),
                'issued_via' => $this->detectDevice($request),
            ]);
            return redirect()->route('permits.show', $permit)->with('success', 'Permit created and submitted for approval successfully!');
        }

        return redirect()->route('permits.show', $permit)->with('success', 'Permit created successfully!');
    }

    /**
     * Display the specified resource.
     */
    public function show(PermitToWork $permit)
    {
        // Check and update if permit has expired
        if ($permit->isExpired()) {
            $permit->update(['status' => 'expired']);
        }
        
        $permit->load(['permitIssuer', 'authorizer', 'receiver', 'locationOwner', 'area', 'methodStatement.creator', 'emergencyPlan.creator', 'riskAssessments']);
        return view('permits.show', compact('permit'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PermitToWork $permit)
    {
        // Contractors cannot edit permits
        if (auth()->user()->role === 'contractor') {
            abort(403, 'Contractors are not allowed to edit permits.');
        }
        
        //if (!in_array($permit->status, ['draft', 'rejected'])) {
        //    return redirect()->route('permits.show', $permit)
        //        ->with('error', 'Only draft and rejected permits can be edited.');
        //}

        // Check if user is the permit creator or administrator
        //if (Auth::id() !== $permit->permit_issuer_id && Auth::user()->role !== 'administrator') {
        //    return redirect()->route('permits.show', $permit)
        //        ->with('error', 'You do not have permission to edit this permit.');
        //}

        $users = User::where('role', '!=', 'contractor')->get();
        $contractors = User::where('role', 'contractor')->with('company')->get();
        $bekaertUsers = User::where('role', 'bekaert')->select('id', 'name', 'email')->orderBy('name')->get();
        $areas = Area::where('is_active', true)->orderBy('name')->get();
        return view('permits.edit', compact('permit', 'users', 'contractors', 'bekaertUsers', 'areas'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PermitToWork $permit)
    {
        // Contractors cannot update permits
        if (auth()->user()->role === 'contractor') {
            abort(403, 'Contractors are not allowed to update permits.');
        }
        
        // Debug logging
        \Log::info('Update attempt', [
            'permit_id' => $permit->id,
            'permit_status' => $permit->status,
            'user_id' => Auth::id(),
            'permit_issuer_id' => $permit->permit_issuer_id,
            'user_role' => Auth::user()->role ?? 'guest',
            'request_data' => $request->except(['_token', '_method'])
        ]);

        // Enhanced validation with better debugging
        $validStatuses = ['draft', 'rejected'];
        if (!in_array($permit->status, $validStatuses)) {
            \Log::warning('Update blocked: wrong status', [
                'current_status' => $permit->status,
                'valid_statuses' => $validStatuses
            ]);
            return redirect()->route('permits.show', $permit)
                ->with('error', "Only permits with status 'draft' or 'rejected' can be updated. Current status: {$permit->status}");
        }

        // Check if user is the permit creator or administrator
        $currentUserId = Auth::id();
        $currentUserRole = Auth::user()->role ?? 'unknown';
        $canEdit = ($currentUserId == $permit->permit_issuer_id) || ($currentUserRole === 'administrator');
        
        if (!$canEdit) {
            \Log::warning('Update blocked: no permission', [
                'user_id' => $currentUserId,
                'permit_issuer_id' => $permit->permit_issuer_id,
                'user_role' => $currentUserRole,
                'can_edit' => $canEdit
            ]);
            return redirect()->route('permits.show', $permit)
                ->with('error', "You do not have permission to update this permit. User: {$currentUserId}, Creator: {$permit->permit_issuer_id}, Role: {$currentUserRole}");
        }

        $validated = $request->validate([
            'work_title' => 'nullable|string|max:255',
            'department' => 'required|string|max:255', 
            'area_id' => 'nullable|exists:areas,id',
            'location' => 'nullable|string|max:255',
            'work_location' => 'required|string|max:255',
            'location_owner_id' => 'nullable|exists:users,id',
            'equipment_tools' => 'required|string',
            'work_area_photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'work_description' => 'nullable|string',
            'responsible_person' => 'required|string|max:255',
            'responsible_person_email' => 'nullable|email|max:255',
            'receiver_name' => 'nullable|string|max:255',
            'receiver_email' => 'nullable|email|max:255',
            'receiver_company_name' => 'nullable|string|max:255',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => ['required', 'date', 'after_or_equal:start_date', function($attribute, $value, $fail) use ($request) {
                if ($request->start_date && $value) {
                    $start = new \DateTime($request->start_date);
                    $end = new \DateTime($value);
                    if ($start->diff($end)->days > 60) {
                        $fail('Tanggal selesai tidak boleh lebih dari 60 hari setelah tanggal mulai.');
                    }
                }
            }],
            'authorizer_id' => 'nullable|exists:users,id',
            'risk_method_assessment' => 'nullable|in:ya,tidak',
            'chemical_usage_storage' => 'nullable|in:ya,tidak',
            'equipment_condition' => 'nullable|in:ya,tidak',
            'asbestos_presence' => 'nullable|in:ya,tidak',
            'atex_area' => 'nullable|in:ya,tidak',
            'gas_storage_area' => 'nullable|in:ya,tidak',
        ]);

        $validated['work_at_heights'] = $request->boolean('work_at_heights');
        $validated['hot_work'] = $request->boolean('hot_work');
        $validated['loto_isolation'] = $request->boolean('loto_isolation');
        $validated['line_breaking'] = $request->boolean('line_breaking');
        $validated['excavation'] = $request->boolean('excavation');
        $validated['confined_spaces'] = $request->boolean('confined_spaces');
        $validated['explosive_atmosphere'] = $request->boolean('explosive_atmosphere');
        $validated['location_owner_as_approver'] = $request->boolean('location_owner_as_approver');
        $validated['form_y_n'] = $request->form_y_n;
        $validated['form_detail'] = $request->form_detail;

        // Handle work area photo upload
        if ($request->hasFile('work_area_photo')) {
            // Delete old photo if exists
            if ($permit->work_area_photo && \Storage::disk('public')->exists($permit->work_area_photo)) {
                \Storage::disk('public')->delete($permit->work_area_photo);
            }
            
            $photo = $request->file('work_area_photo');
            $filename = 'work_area_' . time() . '_' . uniqid() . '.' . $photo->getClientOriginalExtension();
            $path = $photo->storeAs('work_area_photos', $filename, 'public');
            $validated['work_area_photo'] = $path;
        }

        // Debug: Log data before update
        \Log::info('Data to update', ['validated' => $validated]);
        
        try {
            $beforeUpdate = $permit->toArray();
            \Log::info('Before update', ['data' => $beforeUpdate]);
            
            // Try updating
            $updateResult = $permit->update($validated);
            \Log::info('Update method result', ['result' => $updateResult]);
            
            $afterUpdate = $permit->fresh()->toArray();
            \Log::info('After update', ['data' => $afterUpdate]);
            
            // Check if data actually changed
            $changes = [];
            foreach ($validated as $key => $value) {
                if (isset($beforeUpdate[$key]) && $beforeUpdate[$key] != $value) {
                    $changes[$key] = [
                        'from' => $beforeUpdate[$key],
                        'to' => $value
                    ];
                }
            }
            
            \Log::info('Changes detected', ['changes' => $changes]);
            
        } catch (\Exception $e) {
            \Log::error('Update failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Update failed: ' . $e->getMessage());
        }

        return redirect()->route('permits.show', $permit)->with('success', 'Permit updated successfully!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PermitToWork $permit)
    {
        // Contractors cannot delete permits
        if (auth()->user()->role === 'contractor') {
            abort(403, 'Contractors are not allowed to delete permits.');
        }
        
        if ($permit->status !== 'draft') {
            return redirect()->route('permits.index')
                ->with('error', 'Only draft permits can be deleted.');
        }

        $permit->delete();

        return redirect()->route('permits.index')->with('success', 'Permit deleted successfully!');
    }

    /**
     * Submit permit for approval
     */
    public function submit(Request $request, PermitToWork $permit)
    {
        if ($permit->status !== 'draft') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only draft permits can be submitted.');
        }

        $permit->update([
            'status' => 'pending_approval',
            'issued_at' => now(),
            'issued_via' => $this->detectDevice($request),
        ]);

        return redirect()->route('permits.show', $permit)
            ->with('success', 'Permit submitted for approval successfully!');
    }

    /**
     * Approve permit
     */
    public function approve(Request $request, PermitToWork $permit)
    {
        if (!in_array($permit->status, ['pending_approval', 'resubmitted'])) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only pending or resubmitted permits can be approved.');
        }

        // Only bekaert users with EHS department can approve
        if (Auth::user()->role !== 'bekaert' || Auth::user()->department !== 'EHS') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to approve permits. Only EHS users can approve permits.');
        }

        // Also approve method statement if exists and not already approved
        if ($permit->methodStatement && $permit->methodStatement->status !== 'approved') {
            $permit->methodStatement->update(['status' => 'approved']);
        }

        // Mark EHS approval
        $permit->update([
            'authorizer_id' => Auth::id(),
            'authorized_at' => now(),
            'ehs_approval_status' => 'approved',
            'ehs_approved_at' => now(),
        ]);
        
        // Check if all required approvals are done
        $this->checkAndActivatePermit($permit, $this->detectDevice($request));
        
        // Refresh permit to get updated status
        $permit->refresh();
        
        // Send notification email to permit creator, CC location owner and EHS if exists
        $creatorEmail = $permit->user->email ?? null;
        $creatorName = $permit->user->name ?? '';
        $permit->created_by_name = $creatorName;
        $ccEmails = [];
        if ($permit->location_owner_id) {
            $locationOwner = \App\Models\User::find($permit->location_owner_id);
            if ($locationOwner && $locationOwner->email) {
                $ccEmails[] = $locationOwner->email;
            }
        }
        // Add EHS users based on permit's area (or all EHS if no area)
        $ehsEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
        $ccEmails = array_merge($ccEmails, $ehsEmails);
        $ccEmails = array_unique(array_filter($ccEmails));
        
        $message = 'Permit telah disetujui oleh EHS.';
        if ($permit->status === 'active') {
            $message = 'Permit approved and activated successfully! Method Statement has also been approved.';
            if ($creatorEmail) {
                $mail = \Mail::to($creatorEmail);
                if (!empty($ccEmails)) {
                    $mail->cc($ccEmails);
                }
                $mail->send(new \App\Mail\PermitApprovalResult($permit, true, 'permit'));
            }
        } else {
            $message = 'Permit telah disetujui oleh EHS. Menunggu approval dari Location Owner.';
        }

        return redirect()->route('permits.show', $permit)
            ->with('success', $message);
    }

    /**
     * Approve permit by Location Owner
     */
    public function approveByLocationOwner(Request $request, PermitToWork $permit)
    {
        if (!in_array($permit->status, ['pending_approval', 'resubmitted'])) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only pending or resubmitted permits can be approved.');
        }

        // Only the assigned location owner can approve
        if (Auth::id() != $permit->location_owner_id) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to approve this permit. Only the assigned Location Owner can approve.');
        }

        // Check if location owner approval is required
        if (!$permit->location_owner_as_approver) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Location Owner approval is not required for this permit.');
        }

        // Mark Location Owner approval
        $permit->update([
            'location_owner_approval_status' => 'approved',
            'location_owner_approved_at' => now(),
        ]);
        
        // Check if all required approvals are done
        $this->checkAndActivatePermit($permit, $this->detectDevice($request));
        
        // Refresh permit to get updated status
        $permit->refresh();
        
        $message = 'Permit telah disetujui oleh Location Owner.';
        if ($permit->status === 'active') {
            $message = 'Permit approved and activated successfully!';
            
            // Send notification email to permit creator (CC EHS)
            $creatorEmail = $permit->user->email ?? null;
            $creatorName = $permit->user->name ?? '';
            $permit->created_by_name = $creatorName;
            if ($creatorEmail) {
                $ccEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
                $mail = \Mail::to($creatorEmail);
                if (!empty($ccEmails)) {
                    $mail->cc($ccEmails);
                }
                $mail->send(new \App\Mail\PermitApprovalResult($permit, true, 'permit'));
            }
        } else {
            $message = 'Permit telah disetujui oleh Location Owner. Menunggu approval dari EHS.';
        }

        return redirect()->route('permits.show', $permit)
            ->with('success', $message);
    }

    /**
     * Reject permit by Location Owner
     */
    public function rejectByLocationOwner(Request $request, PermitToWork $permit)
    {
        if (!in_array($permit->status, ['pending_approval', 'resubmitted'])) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only pending or resubmitted permits can be rejected.');
        }

        // Only the assigned location owner can reject
        if (Auth::id() != $permit->location_owner_id) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to reject this permit. Only the assigned Location Owner can reject.');
        }

        // Validate rejection reason
        $validated = $request->validate([
            'rejection_reason' => 'required|string|min:10|max:1000'
        ]);

        $permit->update([
            'status' => 'rejected',
            'location_owner_approval_status' => 'rejected',
            'rejection_reason' => 'Ditolak oleh Location Owner: ' . $validated['rejection_reason'],
            'rejected_at' => now(),
            'rejected_by' => Auth::id(),
            'rejected_via' => $this->detectDevice($request),
        ]);
        
        // Send notification email to permit creator (CC EHS)
        $creatorEmail = $permit->user->email ?? null;
        $creatorName = $permit->user->name ?? '';
        $permit->created_by_name = $creatorName;
        if ($creatorEmail) {
            $ccEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
            $mail = \Mail::to($creatorEmail);
            if (!empty($ccEmails)) {
                $mail->cc($ccEmails);
            }
            $mail->send(new \App\Mail\PermitApprovalResult($permit, false, 'permit', $validated['rejection_reason'], 'location_owner'));
        }

        return redirect()->route('permits.show', $permit)
            ->with('warning', 'Permit rejected by Location Owner. The reason has been recorded.');
    }

    /**
     * Check if all required approvals are done and activate permit
     */
    private function checkAndActivatePermit(PermitToWork $permit, string $device = null)
    {
        // Check if EHS has approved
        $ehsApproved = $permit->ehs_approval_status === 'approved';
        
        // Check if Location Owner approval is needed and done
        $locationOwnerApprovalNeeded = $permit->location_owner_as_approver && $permit->location_owner_id;
        $locationOwnerApproved = !$locationOwnerApprovalNeeded || $permit->location_owner_approval_status === 'approved';
        
        // If all required approvals are done, activate the permit
        if ($ehsApproved && $locationOwnerApproved) {
            $updateData = ['status' => 'active'];
            if ($device) {
                $updateData['authorized_via'] = $device;
            }
            $permit->update($updateData);
            
            // Also approve method statement if exists
            if ($permit->methodStatement && $permit->methodStatement->status !== 'approved') {
                $permit->methodStatement->update(['status' => 'approved']);
            }
        }
    }

    /**
     * Reject permit
     */
    public function reject(Request $request, PermitToWork $permit)
    {
        if (!in_array($permit->status, ['pending_approval', 'resubmitted'])) {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only pending or resubmitted permits can be rejected.');
        }

        // Only bekaert users with EHS department can reject
        if (Auth::user()->role !== 'bekaert' || Auth::user()->department !== 'EHS') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to reject permits. Only EHS users can reject permits.');
        }

        // Validate rejection reason
        $validated = $request->validate([
            'rejection_reason' => 'required|string|min:10|max:1000'
        ]);

        $permit->update([
            'status' => 'rejected',
            'ehs_approval_status' => 'rejected',
            'rejection_reason' => $validated['rejection_reason'],
            'rejected_at' => now(),
            'rejected_by' => Auth::id(),
            'rejected_via' => $this->detectDevice($request),
            'authorizer_id' => null,
            'authorized_at' => null,
        ]);
        
        // Send notification email to permit creator (CC Location Owner and EHS)
        $creatorEmail = $permit->user->email ?? null;
        $creatorName = $permit->user->name ?? '';
        $permit->created_by_name = $creatorName;
        if ($creatorEmail) {
            $ccEmails = [];
            if ($permit->location_owner_id) {
                $locationOwner = \App\Models\User::find($permit->location_owner_id);
                if ($locationOwner && $locationOwner->email) {
                    $ccEmails[] = $locationOwner->email;
                }
            }
            // Add EHS users based on permit's area (or all EHS if no area)
            $ehsEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
            $ccEmails = array_merge($ccEmails, $ehsEmails);
            $ccEmails = array_unique(array_filter($ccEmails));
            
            $mail = \Mail::to($creatorEmail);
            if (!empty($ccEmails)) {
                $mail->cc($ccEmails);
            }
            $mail->send(new \App\Mail\PermitApprovalResult($permit, false, 'permit', $validated['rejection_reason']));
        }

        return redirect()->route('permits.show', $permit)
            ->with('warning', 'Permit rejected successfully. The reason has been recorded and the permit creator can edit and resubmit.');
    }

    /**
     * Resubmit rejected permit for approval
     */
    public function resubmit(PermitToWork $permit)
    {
        // Check if permit is rejected
        //if ($permit->status !== 'rejected') {
        //    return redirect()->route('permits.show', $permit)
        //        ->with('error', 'Only rejected permits can be resubmitted.');
        //}

        // Check if user is the permit creator
        //if (Auth::id() !== $permit->permit_issuer_id) {
        //    return redirect()->route('permits.show', $permit)
        //        ->with('error', 'Only the permit creator can resubmit a rejected permit.');
        //}

        $permit->update([
            'status' => 'pending_approval',
            'rejection_reason' => null,
            'rejected_at' => null,
            'rejected_by' => null,
            'issued_at' => now(),
            'ehs_approval_status' => 'pending',
            'ehs_approved_at' => null,
            'location_owner_approval_status' => $permit->location_owner_as_approver ? 'pending' : null,
            'location_owner_approved_at' => null,
        ]);

        // Send email to EHS team and Location Owner (if applicable)
        $emailSent = false;
        $ehsCount = 0;
        $locationOwnerNotified = false;
        
        try {
            // Get EHS users based on permit's area (or all EHS if no area)
            $ehsUsers = \App\Services\EhsEmailService::getEhsUsers($permit->area_id);
            $ehsEmails = $ehsUsers->pluck('email')->filter()->unique()->toArray();
            $ehsCount = $ehsUsers->count();
            
            // Get all recipients (EHS + Location Owner if applicable)
            $toEmails = $ehsEmails;
            
            // Add Location Owner to recipients if location_owner_as_approver is true
            if ($permit->location_owner_as_approver && $permit->locationOwner) {
                $locationOwnerEmail = $permit->locationOwner->email;
                if ($locationOwnerEmail && !in_array($locationOwnerEmail, $toEmails)) {
                    $toEmails[] = $locationOwnerEmail;
                    $locationOwnerNotified = true;
                }
            }
            
            // Get permit creator email for CC
            $ccEmails = [];
            if ($permit->permitIssuer && $permit->permitIssuer->email) {
                $ccEmails[] = $permit->permitIssuer->email;
            }
            
            if (count($toEmails) > 0) {
                $mail = \Mail::to($toEmails);
                if (count($ccEmails) > 0) {
                    $mail->cc($ccEmails);
                }
                $mail->send(new \App\Mail\PermitApprovalRequest($permit));
                $emailSent = true;
            }
        } catch (\Exception $e) {
            \Log::error('Resubmit email failed', ['error' => $e->getMessage()]);
        }
        
        $recipients = [];
        if ($ehsCount > 0) {
            $recipients[] = "{$ehsCount} EHS member(s)";
        }
        if ($locationOwnerNotified) {
            $recipients[] = "Location Owner";
        }
        
        $message = $emailSent 
            ? "Permit resubmitted! " . implode(' and ', $recipients) . " have been notified via email."
            : "Permit resubmitted for approval successfully!";

        return redirect()->route('permits.show', $permit)
            ->with('success', $message);
    }

    /**
     * Detect whether request came from a mobile or desktop device.
     */
    private function detectDevice(Request $request): string
    {
        $ua = strtolower($request->userAgent() ?? '');
        foreach (['mobile', 'android', 'iphone', 'ipad', 'ipod', 'blackberry', 'windows phone', 'opera mini', 'opera mobi'] as $kw) {
            if (str_contains($ua, $kw)) {
                return 'Mobile';
            }
        }
        return 'Desktop';
    }

    /**
     * Generate unique permit number with format PTW-YYYY-MM-XXXX
     */
    private function generateUniquePermitNumber()
    {
        $year = date('Y');
        $month = date('m');
        $prefix = "PTW-{$year}-{$month}-";
        
        // Get the latest permit number for current year and month
        $latestPermit = PermitToWork::where('permit_number', 'LIKE', $prefix . '%')
            ->orderBy('permit_number', 'desc')
            ->first();
        
        if ($latestPermit) {
            // Extract sequence number from latest permit
            $latestSequence = (int) substr($latestPermit->permit_number, -4);
            $newSequence = $latestSequence + 1;
        } else {
            // First permit for this year-month
            $newSequence = 1;
        }
        
        // Format sequence with leading zeros
        $sequence = str_pad($newSequence, 4, '0', STR_PAD_LEFT);
        $permitNumber = $prefix . $sequence;
        
        // Double check for uniqueness (edge case protection)
        while (PermitToWork::where('permit_number', $permitNumber)->exists()) {
            $newSequence++;
            $sequence = str_pad($newSequence, 4, '0', STR_PAD_LEFT);
            $permitNumber = $prefix . $sequence;
        }
        
        return $permitNumber;
    }

    /**
     * Request approval for permit
     */
    public function requestApproval(Request $request, PermitToWork $permit)
    {
        // Validate risk assessment fields
        $validated = $request->validate([
            'risk_method_assessment' => 'required|in:ya,tidak',
            'chemical_usage_storage' => 'required|in:ya,tidak',
            'equipment_condition' => 'required|in:ya,tidak',
            'asbestos_presence' => 'required|in:ya,tidak',
            'atex_area' => 'required|in:ya,tidak',
            'gas_storage_area' => 'required|in:ya,tidak',
        ], [
            'risk_method_assessment.required' => 'Penilaian Risiko & Pernyataan Metode harus diisi.',
            'chemical_usage_storage.required' => 'Penggunaan dan Penyimpanan Bahan Kimia harus diisi.',
            'equipment_condition.required' => 'Kondisi Peralatan harus diisi.',
            'asbestos_presence.required' => 'Status Asbes harus diisi.',
            'atex_area.required' => 'Status Area ATEX harus diisi.',
            'gas_storage_area.required' => 'Status Area Penyimpanan Gas harus diisi.',
        ]);

        // Add logging for debugging
        \Log::info('Request Approval started', [
            'permit_id' => $permit->id,
            'user_id' => Auth::id(),
            'permit_issuer_id' => $permit->permit_issuer_id,
            'status' => $permit->status
        ]);

        // Check if user is the permit creator or admin
        $isCreator = Auth::id() == $permit->permit_issuer_id;
        $isAdmin = Auth::user() && Auth::user()->role === 'administrator';
        
        if (!$isCreator && !$isAdmin) {
            \Log::warning('Request Approval access denied', ['user_id' => Auth::id()]);
            return redirect()->back()
                ->with('error', 'Access denied. Only the permit creator can request approval.');
        }

        // Check if permit can be submitted for approval
        if (!in_array($permit->status, ['draft', 'rejected', 'resubmitted'])) {
            \Log::warning('Request Approval invalid status', ['status' => $permit->status]);
            return redirect()->back()
                ->with('error', 'This permit cannot be submitted for approval in its current status.');
        }

        // Check if method statement exists and is completed
        $hasMS = $permit->methodStatement ? true : false;
        $msCompleted = $hasMS && $permit->methodStatement->status === 'completed';
        
        if (!$msCompleted) {
            \Log::warning('Request Approval MS not completed', ['hasMS' => $hasMS]);
            return redirect()->back()
                ->with('error', 'Method Statement must be completed before requesting approval.');
        }

        // Check if emergency plan exists and is completed
        $hasEP = $permit->emergencyPlan ? true : false;
        $epCompleted = $hasEP && $permit->emergencyPlan->status === 'completed';
        
        if (!$epCompleted) {
            \Log::warning('Request Approval EP not completed', ['hasEP' => $hasEP]);
            return redirect()->back()
                ->with('error', 'Emergency & Escape Plan must be completed before requesting approval.');
        }

        // Update permit status and risk assessment fields
        $permit->update([
            'status' => 'pending_approval',
            'ehs_approval_status' => 'pending',
            'location_owner_approval_status' => $permit->location_owner_as_approver ? 'pending' : null,
            'risk_method_assessment' => $validated['risk_method_assessment'],
            'chemical_usage_storage' => $validated['chemical_usage_storage'],
            'equipment_condition' => $validated['equipment_condition'],
            'asbestos_presence' => $validated['asbestos_presence'],
            'atex_area' => $validated['atex_area'],
            'gas_storage_area' => $validated['gas_storage_area'],
        ]);
        
        \Log::info('Request Approval status updated to pending_approval');

        // Try to send email, but don't fail if email fails
        $emailSent = false;
        $ehsCount = 0;
        $locationOwnerNotified = false;
        
        try {
            // Get EHS users based on permit's area (or all EHS if no area)
            $ehsUsers = \App\Services\EhsEmailService::getEhsUsers($permit->area_id);
            $ehsEmails = $ehsUsers->pluck('email')->filter()->unique()->toArray();
            $ehsCount = $ehsUsers->count();
            
            // Get all recipients (EHS + Location Owner if applicable)
            $toEmails = $ehsEmails;
            
            // Add Location Owner to recipients if location_owner_as_approver is true
            if ($permit->location_owner_as_approver && $permit->locationOwner) {
                $locationOwnerEmail = $permit->locationOwner->email;
                if ($locationOwnerEmail && !in_array($locationOwnerEmail, $toEmails)) {
                    $toEmails[] = $locationOwnerEmail;
                    $locationOwnerNotified = true;
                }
            }
            
            // Get permit creator email for CC
            $ccEmails = [];
            if ($permit->permitIssuer && $permit->permitIssuer->email) {
                $ccEmails[] = $permit->permitIssuer->email;
            }
            
            if (count($toEmails) > 0) {
                $mail = Mail::to($toEmails);
                if (count($ccEmails) > 0) {
                    $mail->cc($ccEmails);
                }
                $mail->send(new PermitApprovalRequest($permit));
                $emailSent = true;
                \Log::info('Request Approval email sent', [
                    'to' => $toEmails,
                    'cc' => $ccEmails
                ]);
            }
        } catch (\Exception $e) {
            \Log::error('Request Approval email failed', ['error' => $e->getMessage()]);
            // Continue without email - don't rollback
        }

        $recipients = [];
        if ($ehsCount > 0) {
            $recipients[] = "{$ehsCount} EHS member(s)";
        }
        if ($locationOwnerNotified) {
            $recipients[] = "Location Owner";
        }
        
        $message = $emailSent 
            ? "Approval request sent successfully! " . implode(' and ', $recipients) . " have been notified via email."
            : "Approval request submitted successfully! (Email notification may have failed)";

        return redirect()->route('permits.show', $permit)
            ->with('success', $message);
    }

    /**
     * Mark permit as completed
     */
    public function complete(Request $request, PermitToWork $permit)
    {
        // Add logging for debugging
        \Log::info('Complete request started', [
            'permit_id' => $permit->id,
            'permit_status' => $permit->status,
            'user_id' => auth()->id(),
            'permit_issuer_id' => $permit->permit_issuer_id,
            'user_role' => auth()->user()->role ?? 'unknown'
        ]);

        try {
            // Simplified authorization check
            $userId = auth()->id();
            $userRole = auth()->user()->role ?? '';
            $isPermitIssuer = ($userId == $permit->permit_issuer_id);
            $isAdmin = ($userRole === 'administrator');
            
            \Log::info('Complete authorization check', [
                'user_id' => $userId,
                'permit_issuer_id' => $permit->permit_issuer_id,
                'is_permit_issuer' => $isPermitIssuer,
                'user_role' => $userRole,
                'is_admin' => $isAdmin
            ]);

            if (!$isPermitIssuer && !$isAdmin) {
                \Log::warning('Complete request unauthorized', [
                    'user_id' => $userId,
                    'permit_issuer_id' => $permit->permit_issuer_id,
                    'user_role' => $userRole
                ]);
                
                return redirect()->back()
                    ->with('error', 'You do not have permission to complete this permit.');
            }

            // Check permit status
            $validStatuses = ['active', 'expired'];
            if (!in_array($permit->status, $validStatuses)) {
                \Log::warning('Complete request invalid status', [
                    'permit_status' => $permit->status,
                    'valid_statuses' => $validStatuses
                ]);
                
                return redirect()->back()
                    ->with('error', 'Only active or expired permits can be marked as completed.');
            }

            // Validate completion form data
            $validated = $request->validate([
                'work_status' => 'required|in:selesai,belum_selesai',
                'work_status_detail' => 'required|string|min:10|max:1000',
                'area_installation_status' => 'required|in:siap_dioperasikan,belum_siap',
                'area_installation_detail' => 'required|string|min:10|max:1000',
            ], [
                'work_status_detail.required' => 'Detail status pekerjaan wajib diisi.',
                'work_status_detail.min' => 'Detail status pekerjaan minimal 10 karakter.',
                'area_installation_detail.required' => 'Detail status area/instalasi/peralatan wajib diisi.',
                'area_installation_detail.min' => 'Detail status area/instalasi/peralatan minimal 10 karakter.',
            ]);

            \Log::info('Updating permit to completed', [
                'permit_id' => $permit->id,
                'current_status' => $permit->status,
                'completion_data' => $validated
            ]);

            // Update permit status to completed with completion details
            $permit->update([
                'status' => 'completed',
                'work_status' => $validated['work_status'],
                'work_status_detail' => $validated['work_status_detail'],
                'area_installation_status' => $validated['area_installation_status'],
                'area_installation_detail' => $validated['area_installation_detail'],
                'completed_at' => now(),
                'completed_by' => auth()->id(),
                'completed_via' => $this->detectDevice($request),
            ]);

            \Log::info('Complete request successful', [
                'permit_id' => $permit->id,
                'new_status' => 'completed'
            ]);

            return redirect()->route('permits.show', $permit)
                ->with('success', 'Permit has been marked as completed successfully.');

        } catch (\Exception $e) {
            \Log::error('Complete request failed', [
                'permit_id' => $permit->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return redirect()->back()
                ->with('error', 'Failed to complete permit. Please try again.');
        }
    }

    /**
     * Extend an expired permit
     */
    public function extend(Request $request, PermitToWork $permit)
    {
        // Add logging for debugging
        \Log::info('Extension request started', [
            'permit_id' => $permit->id,
            'permit_status' => $permit->status,
            'user_id' => auth()->id(),
            'permit_issuer_id' => $permit->permit_issuer_id,
            'user_role' => auth()->user()->role ?? 'unknown'
        ]);

        // Simplified permission check
        $isPermitCreator = (auth()->id() == $permit->permit_issuer_id);
        $isAdmin = (auth()->user()->role === 'administrator');
        
        if (!$isPermitCreator && !$isAdmin) {
            \Log::warning('Extension denied - permission', [
                'user_id' => auth()->id(),
                'permit_issuer_id' => $permit->permit_issuer_id,
                'user_role' => auth()->user()->role
            ]);
            return redirect()->back()
                ->with('error', 'You do not have permission to extend this permit.');
        }

        // Check if permit is expired
        if ($permit->status !== 'expired') {
            \Log::warning('Extension denied - status', [
                'permit_status' => $permit->status,
                'required' => 'expired'
            ]);
            return redirect()->back()
                ->with('error', 'Only expired permits can be extended.');
        }

        // Simplified validation - calculate max date properly
        $originalEndDate = \Carbon\Carbon::parse($permit->end_date);
        $maxExtensionDate = $originalEndDate->copy()->addDays(60);
        
        $validated = $request->validate([
            'end_date' => [
                'required', 
                'date',
                'after:' . $originalEndDate->format('Y-m-d'),
                'before_or_equal:' . $maxExtensionDate->format('Y-m-d')
            ],
            'extension_reason' => 'required|string|max:500'
        ]);
        
        \Log::info('Extension validation passed', $validated);

        // Store original end date for email
        $originalEndDate = $permit->end_date;
        
        \Log::info('Updating permit for extension', [
            'permit_id' => $permit->id,
            'new_end_date' => $validated['end_date'],
            'original_end_date' => $originalEndDate->format('Y-m-d')
        ]);
        
        // Update permit for extension request
        $permit->update([
            'end_date' => $validated['end_date'],
            'status' => 'pending_extension_approval',
            'extension_reason' => $validated['extension_reason'],
            'extended_at' => now(),
            'extended_by' => auth()->id()
        ]);

        \Log::info('Permit updated successfully', [
            'permit_id' => $permit->id,
            'new_status' => $permit->fresh()->status
        ]);

        // Try to send email notification, but don't fail if email fails
        try {
            // Get EHS users based on permit's area (or all EHS if no area)
            $ehsUsers = \App\Services\EhsEmailService::getEhsUsers($permit->area_id);
            
            $ehsEmails = $ehsUsers->pluck('email')->filter()->unique()->toArray();
            
            if (count($ehsEmails) > 0) {
                \Mail::to($ehsEmails)->send(new \App\Mail\PermitExtensionRequest($permit, $originalEndDate, $validated['end_date']));
                \Log::info('Extension request email sent successfully', ['to' => $ehsEmails]);
            }
            
            $ehsCount = $ehsUsers->count();
            $message = "Extension request submitted successfully!";
            if ($ehsCount > 0) {
                $message .= " {$ehsCount} EHS member(s) have been notified via email for approval.";
            }
            
        } catch (\Exception $emailError) {
            \Log::error('Extension email failed but permit updated: ' . $emailError->getMessage());
            $message = "Extension request submitted successfully! (Email notification failed but request is recorded)";
        }

        return redirect()->route('permits.show', $permit)
            ->with('success', $message);
    }

    /**
     * Approve extension request (EHS only)
     */
    public function approveExtension(PermitToWork $permit)
    {
        // Check if permit is in pending extension approval status
        if ($permit->status !== 'pending_extension_approval') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only permits with pending extension approval can be approved.');
        }

        // Only bekaert users with EHS department can approve extensions
        if (auth()->user()->role !== 'bekaert' || auth()->user()->department !== 'EHS') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to approve extensions. Only EHS users can approve extensions.');
        }

        try {
            // Approve the extension - change status back to active
            $permit->update([
                'status' => 'active',
                'authorizer_id' => auth()->id(),
                'authorized_at' => now(),
            ]);

            // Send notification email to permit creator
            $creatorEmail = $permit->permitIssuer->email ?? null;
            \Log::info('Sending extension approval email', [
                'permit_id' => $permit->id,
                'creator_email' => $creatorEmail
            ]);
            
            if ($creatorEmail) {
                try {
                    // CC EHS users based on permit's area (or all EHS if no area)
                    $ccEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
                    $mail = \Mail::to($creatorEmail);
                    if (!empty($ccEmails)) {
                        $mail->cc($ccEmails);
                    }
                    $mail->send(new \App\Mail\PermitApprovalResult($permit, true, 'extension'));
                    \Log::info('Extension approval email sent successfully', [
                        'permit_id' => $permit->id,
                        'to' => $creatorEmail,
                        'cc' => $ccEmails
                    ]);
                } catch (\Exception $mailException) {
                    \Log::error('Failed to send extension approval email', [
                        'permit_id' => $permit->id,
                        'to' => $creatorEmail,
                        'error' => $mailException->getMessage()
                    ]);
                    // Don't fail the approval process due to email failure
                }
            } else {
                \Log::warning('No creator email found for extension approval notification', [
                    'permit_id' => $permit->id
                ]);
            }

            return redirect()->route('permits.show', $permit)
                ->with('success', 'Extension has been approved successfully. Permit is now active until ' . 
                       $permit->end_date->format('d M Y') . '.');

        } catch (\Exception $e) {
            \Log::error('Extension approval failed: ' . $e->getMessage());
            return redirect()->back()
                ->with('error', 'Failed to approve extension: ' . $e->getMessage());
        }
    }

    /**
     * Reject extension request (EHS only)
     */
    public function rejectExtension(Request $request, PermitToWork $permit)
    {
        // Check if permit is in pending extension approval status
        if ($permit->status !== 'pending_extension_approval') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'Only permits with pending extension approval can be rejected.');
        }

        // Only bekaert users with EHS department can reject extensions
        if (auth()->user()->role !== 'bekaert' || auth()->user()->department !== 'EHS') {
            return redirect()->route('permits.show', $permit)
                ->with('error', 'You do not have permission to reject extensions. Only EHS users can reject extensions.');
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500'
        ]);

        try {
            // Reject the extension - change status back to expired
            $permit->update([
                'status' => 'expired',
                'rejection_reason' => $validated['rejection_reason'],
                'rejected_at' => now(),
                'rejected_by' => auth()->id(),
            ]);

            // Send notification email to permit creator
            $creatorEmail = $permit->permitIssuer->email ?? null;
            \Log::info('Sending extension rejection email', [
                'permit_id' => $permit->id,
                'creator_email' => $creatorEmail
            ]);
            
            if ($creatorEmail) {
                try {
                    // CC EHS users based on permit's area (or all EHS if no area)
                    $ccEmails = \App\Services\EhsEmailService::getEhsEmails($permit->area_id);
                    $mail = \Mail::to($creatorEmail);
                    if (!empty($ccEmails)) {
                        $mail->cc($ccEmails);
                    }
                    $mail->send(new \App\Mail\PermitApprovalResult($permit, false, 'extension'));
                    \Log::info('Extension rejection email sent successfully', [
                        'permit_id' => $permit->id,
                        'to' => $creatorEmail,
                        'cc' => $ccEmails
                    ]);
                } catch (\Exception $mailException) {
                    \Log::error('Failed to send extension rejection email', [
                        'permit_id' => $permit->id,
                        'to' => $creatorEmail,
                        'error' => $mailException->getMessage()
                    ]);
                    // Don't fail the rejection process due to email failure
                }
            } else {
                \Log::warning('No creator email found for extension rejection notification', [
                    'permit_id' => $permit->id
                ]);
            }

            return redirect()->route('permits.show', $permit)
                ->with('success', 'Extension has been rejected. Permit remains expired.');

        } catch (\Exception $e) {
            \Log::error('Extension rejection failed: ' . $e->getMessage());
            return redirect()->back()
                ->with('error', 'Failed to reject extension: ' . $e->getMessage());
        }
    }

    /**
     * Download permit as PDF
     */
    public function downloadPdf(PermitToWork $permit)
    {
        try {
            // Load relationships
            $permit->load([
                'permitIssuer', 
                'authorizer', 
                'receiver', 
                'methodStatement',
                'emergencyPlan',
                'locationOwner'
            ]);

            // Check if user has permission to download
            if (!in_array($permit->status, ['active', 'completed'])) {
                return redirect()->back()
                    ->with('error', 'PDF can only be downloaded for active or completed permits.');
            }

            // Get responsible persons with their phone numbers from users table
            $responsiblePersonsWithPhones = [];
            if ($permit->methodStatement) {
                $responsiblePersonsData = $permit->methodStatement->responsible_persons;
                
                if ($responsiblePersonsData && is_array($responsiblePersonsData)) {
                    foreach ($responsiblePersonsData as $person) {
                        if (is_array($person) && isset($person['email']) && !empty($person['email'])) {
                            // Find user by email to get phone number
                            $user = \App\Models\User::where('email', $person['email'])->first();
                            $responsiblePersonsWithPhones[] = [
                                'name' => $user ? (string)$user->name : (string)($person['name'] ?? $person['email']),
                                'email' => (string)$person['email'],
                                'phone' => $user && $user->phone ? (string)$user->phone : 'Not found'
                            ];
                        }
                    }
                }
            }

            // Generate QR Code
            $qrUrl = url('/permits/' . $permit->id);
            $renderer = new ImageRenderer(
                new RendererStyle(80),
                new SvgImageBackEnd()
            );
            $writer = new Writer($renderer);
            $qrCode = base64_encode($writer->writeString($qrUrl));

            $pdf = \PDF::loadView('permits.pdf_simple', compact('permit', 'qrCode', 'responsiblePersonsWithPhones'));
            
            return $pdf->download('permit-' . $permit->permit_number . '.pdf');
        } catch (\Exception $e) {
            \Log::error('PDF Generation Error: ' . $e->getMessage());
            return redirect()->back()
                ->with('error', 'Failed to generate PDF: ' . $e->getMessage());
        }
    }

    /**
     * Export permits to Excel/CSV based on current filters
     */
    public function export(Request $request)
    {
        $query = PermitToWork::with(['user', 'permitIssuer', 'authorizer', 'receiver', 'locationOwner', 'methodStatement']);
        
        // Contractors can only see permits from their company
        $currentUser = auth()->user();
        if ($currentUser->role === 'contractor' && $currentUser->company_id) {
            $companyName = $currentUser->company->company_name ?? null;
            if ($companyName) {
                $query->where('receiver_company_name', $companyName);
            }
        }
        
        // Filter by status
        if ($request->filled('status')) {
            $status = $request->get('status');
            if ($status === 'pending') {
                $query->where('status', 'pending_approval');
            } else {
                $query->where('status', $status);
            }
        }
        
        // Search by work title, location, permit number, or creator name
        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function($q) use ($search) {
                $q->where('work_title', 'like', '%' . $search . '%')
                  ->orWhere('work_location', 'like', '%' . $search . '%')
                  ->orWhere('permit_number', 'like', '%' . $search . '%')
                  ->orWhere('department', 'like', '%' . $search . '%')
                  ->orWhereHas('permitIssuer', function($q) use ($search) {
                      $q->where('name', 'like', '%' . $search . '%');
                  });
            });
        }

        // Filter by work date range (show permits active during this period)
        if ($request->filled('date_from')) {
            // Permit end_date must be >= date_from (permit still active on or after filter start)
            $query->whereDate('end_date', '>=', $request->get('date_from'));
        }
        if ($request->filled('date_to')) {
            // Permit start_date must be <= date_to (permit already started before filter end)
            $query->whereDate('start_date', '<=', $request->get('date_to'));
        }

        // Filter by company
        if ($request->filled('company')) {
            $query->where('receiver_company_name', $request->get('company'));
        }

        $permits = $query->withCount([
            'inspections',
            'inspections as inspections_today_count' => function ($q) {
                $q->whereDate('created_at', today());
            }
        ])->latest()->get();

        $today    = \Carbon\Carbon::today();
        $filename = 'permits_export_' . date('Y-m-d_His') . '.xls';

        $html  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $html .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"';
        $html .= ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";
        $html .= '<Styles>';
        $html .= '<Style ss:ID="header"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#1A3A6B" ss:Pattern="Solid"/></Style>';
        $html .= '<Style ss:ID="even"><Interior ss:Color="#F8F9FA" ss:Pattern="Solid"/></Style>';
        $html .= '<Style ss:ID="pctGreen"><Font ss:Bold="1" ss:Color="#28A745"/></Style>';
        $html .= '<Style ss:ID="pctOrange"><Font ss:Bold="1" ss:Color="#FD7E14"/></Style>';
        $html .= '<Style ss:ID="pctRed"><Font ss:Bold="1" ss:Color="#DC3545"/></Style>';
        $html .= '</Styles>' . "\n";
        $html .= '<Worksheet ss:Name="Permits"><Table>' . "\n";

        $headers = ['Permit Number','Work Title','Company/Contractor','Permit Receiver','Location','Location Owner',
                    'Start Date','End Date','Days','Target Inspections','Total Inspections','Achievement (%)','Inspections Today',
                    'Method Statement Confirmation','Confirmation Percentage','Status','Created By','Permit Issuer','Created At'];
        $html .= '<Row>';
        foreach ($headers as $h) {
            $html .= '<Cell ss:StyleID="header"><Data ss:Type="String">' . htmlspecialchars($h) . '</Data></Cell>';
        }
        $html .= '</Row>' . "\n";

        $rowNum = 2;
        foreach ($permits as $permit) {
            $metrics    = $permit->inspectionMetrics($today);
            $days       = $metrics['days'];
            $target     = $metrics['target'];
            $notStarted = $metrics['not_started'];
            $count      = $permit->inspections_count ?? 0;
            $pct        = ($target !== null && $target > 0) ? round($count / $target * 100) : null;
            $confirmationProgress = $permit->methodStatement
                ? $permit->methodStatement->responsiblePersonConfirmationCounts()
                : null;
            $confirmationPercentage = $confirmationProgress && $confirmationProgress['total'] > 0
                ? (int) round($confirmationProgress['confirmed'] / $confirmationProgress['total'] * 100)
                : null;

            $daysCell = $days === null
                ? ['String', '-']
                : ($notStarted ? ['String', 'Not Started'] : ['Number', $days]);
            $targetCell = $days === null
                ? ['String', '-']
                : ($days <= 0 ? ['String', 'Not Started'] : ['Number', $target]);

            $rowStyle = ($rowNum % 2 === 0) ? ' ss:StyleID="even"' : '';
            $pctStyle = '';
            if ($pct !== null) {
                $pctStyle = $pct >= 100 ? ' ss:StyleID="pctGreen"' : ($pct >= 50 ? ' ss:StyleID="pctOrange"' : ' ss:StyleID="pctRed"');
            }

            $cells = [
                ['String', $permit->permit_number],
                ['String', $permit->work_title],
                ['String', $permit->receiver_company_name ?? '-'],
                ['String', $permit->receiver->name ?? ($permit->receiver_name ?? '-')],
                ['String', $permit->work_location ?? '-'],
                ['String', $permit->locationOwner->name ?? '-'],
                ['String', $permit->start_date ? $permit->start_date->format('d/m/Y') : '-'],
                ['String', $permit->end_date   ? $permit->end_date->format('d/m/Y')   : '-'],
                $daysCell,
                $targetCell,
                ['Number', $count],
                ['String', $pct !== null ? $pct . '%' : '-', $pctStyle],
                ['Number', $permit->inspections_today_count ?? 0],
                ['String', $confirmationProgress && $confirmationProgress['total'] > 0
                    ? $confirmationProgress['confirmed'] . '/' . $confirmationProgress['total']
                    : '-'],
                ['String', $confirmationPercentage !== null ? $confirmationPercentage . '%' : '-'],
                ['String', ucfirst(str_replace('_', ' ', $permit->status))],
                ['String', $permit->user->name ?? '-'],
                ['String', $permit->permitIssuer->name ?? '-'],
                ['String', $permit->created_at ? $permit->created_at->format('d/m/Y H:i') : '-'],
            ];

            $html .= '<Row' . $rowStyle . '>';
            foreach ($cells as $cell) {
                $type  = $cell[0];
                $value = htmlspecialchars((string)$cell[1]);
                $style = $cell[2] ?? '';
                $html .= '<Cell' . $style . '><Data ss:Type="' . $type . '">' . $value . '</Data></Cell>';
            }
            $html .= '</Row>' . "\n";
            $rowNum++;
        }

        $html .= '</Table></Worksheet></Workbook>';

        return response($html, 200, [
            'Content-Type'        => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'max-age=0',
        ]);
    }
}
