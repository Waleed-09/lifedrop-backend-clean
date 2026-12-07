<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBloodRequestRequest;
use App\Jobs\MatchDonorsJob;
use App\Models\BloodRequest;
use Illuminate\Http\Request;

class BloodRequestController extends Controller
{
    /**
     * Publicly list active blood requests without leaking requester contact details.
     */
    public function index(Request $request)
    {
        $requests = BloodRequest::with('requester:id,name,city')
            ->whereIn('status', ['open', 'matched'])
            ->latest()
            ->get();

        return response()->json($requests, 200);
    }

    public function store(StoreBloodRequestRequest $request)
    {
        $bloodRequest = BloodRequest::create([
            ...$request->validated(),
            'requester_id' => $request->user()->id,
            'status' => 'open',
        ]);

        // Queued so the API responds instantly even for large donor pools.
        MatchDonorsJob::dispatch($bloodRequest);

        return response()->json($bloodRequest->load('requester:id,name,city'), 201);
    }

    public function show(Request $request, BloodRequest $request_)
    {
        $user = $request->user('sanctum');

        $isAuthorizedContactViewer = $user && (
            $user->role === 'admin'
            || $user->id === $request_->requester_id
            || $request_->matchedDonors()->where('users.id', $user->id)->wherePivot('status', 'accepted')->exists()
        );

        if ($isAuthorizedContactViewer) {
            return response()->json($request_->load([
                'requester:id,name,city,phone',
                'matchedDonors' => fn ($q) => $q->select('users.id', 'users.name', 'users.blood_group', 'users.city', 'users.phone'),
            ]));
        }

        return response()->json($request_->load('requester:id,name,city'));
    }

    public function update(Request $request, BloodRequest $request_)
    {
        $user = $request->user();
        abort_unless(
            $user->role === 'admin' || $user->id === $request_->requester_id,
            403,
            'Only the requester or an administrator can update this request.'
        );

        $request->validate(['status' => ['required', 'in:open,matched,fulfilled,cancelled']]);
        $request_->update(['status' => $request->string('status')]);

        return response()->json($request_);
    }

    /**
     * A donor accepts a matched request. Contact details are revealed only after matching.
     */
    public function accept(Request $request, BloodRequest $bloodRequest)
    {
        $donor = $request->user();
        abort_unless($donor->role === 'donor', 403, 'Only donors can accept requests.');
        abort_unless($donor->is_eligible, 422, "Donor is currently in a 90-day recovery cooldown period ({$donor->days_until_eligible} days remaining).");

        $bloodRequest->matchedDonors()->syncWithoutDetaching([
            $donor->id => ['status' => 'accepted', 'responded_at' => now()],
        ]);

        $bloodRequest->update(['status' => 'matched']);

        // Contact details are safe to reveal now that both sides are matched.
        return response()->json([
            'request' => $bloodRequest,
            'donor_contact' => ['name' => $donor->name, 'phone' => $donor->phone],
            'requester_contact' => [
                'name' => $bloodRequest->requester->name,
                'phone' => $bloodRequest->requester->phone,
            ],
        ]);
    }
}
