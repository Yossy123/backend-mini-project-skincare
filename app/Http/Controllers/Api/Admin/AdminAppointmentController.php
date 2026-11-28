<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminAppointmentStoreRequest;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Services\Booking\BookingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdminAppointmentController extends Controller
{
    public function __construct(protected BookingService $bookingService) {}

    /**
     * Create an appointment for a walk-in or phone-booked patient.
     */
    public function store(AdminAppointmentStoreRequest $request): JsonResponse
    {
        $appointment = $this->bookingService->createBookingForPatient($request->validated(), $request->user());

        return response()->json([
            'success' => true,
            'message' => "Reservasi {$appointment->booking_code} berhasil dibuat untuk {$appointment->patient->name}.",
            'data' => $appointment,
        ], 201);
    }

    /**
     * List all appointments with filtering & pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Appointment::with(['patient', 'doctor', 'service', 'statusHistories']);

        if ($request->filled('date')) {
            $query->where('appointment_date', $request->date);
        }

        if ($request->filled('doctor_id')) {
            $query->where('doctor_id', $request->doctor_id);
        }

        if ($request->filled('service_id')) {
            $query->where('service_id', $request->service_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $needle = '%'.mb_strtolower(trim((string) $request->search)).'%';
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(booking_code) LIKE ?', [$needle])
                    ->orWhereHas('patient', function ($pq) use ($needle) {
                        $pq->whereRaw('LOWER(name) LIKE ?', [$needle])
                            ->orWhereRaw('LOWER(phone) LIKE ?', [$needle])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$needle]);
                    });
            });
        }

        $appointments = $query->orderByDesc('appointment_date')
            ->orderByDesc('start_time')
            ->paginate($request->input('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $appointments,
        ]);
    }

    /**
     * Show single appointment with full dossier.
     */
    public function show(int $id): JsonResponse
    {
        $appointment = Appointment::with(['patient', 'doctor', 'service', 'statusHistories.changer'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $appointment,
        ]);
    }

    /**
     * Update appointment status.
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:'.AppointmentStatus::validationList(),
            'notes' => 'nullable|string|max:1000',
            'cancellation_reason' => 'nullable|string|max:1000',
        ]);

        $appointment = Appointment::findOrFail($id);

        if ($validated['status'] === AppointmentStatus::Cancelled->value && ! empty($validated['cancellation_reason'])) {
            $appointment->cancellation_reason = $validated['cancellation_reason'];
        }

        $appointment->logStatusChange(
            $validated['status'],
            $request->user()->id,
            $validated['notes'] ?? ('Status diubah menjadi '.$validated['status'].' oleh admin')
        );

        return response()->json([
            'success' => true,
            'message' => 'Status appointment berhasil diperbarui menjadi '.$validated['status'],
            'data' => $appointment->load(['patient', 'doctor', 'service', 'statusHistories']),
        ]);
    }

    /**
     * Reschedule or update appointment details.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $appointment = Appointment::findOrFail($id);

        $validated = $request->validate([
            'doctor_id' => 'nullable|exists:doctors,id',
            'service_id' => 'nullable|exists:services,id',
            'appointment_date' => 'nullable|date_format:Y-m-d',
            'start_time' => 'nullable|date_format:H:i',
            'consultation_mode' => 'nullable|in:offline,online',
            'doctor_notes' => 'nullable|string',
            'diagnosis' => 'nullable|string',
            'treatment_plan' => 'nullable|string',
            'prescription' => 'nullable|string',
        ]);

        DB::transaction(function () use ($appointment, $validated): void {
            $scheduleChanged = ! empty($validated['doctor_id'])
                || ! empty($validated['service_id'])
                || ! empty($validated['appointment_date'])
                || ! empty($validated['start_time']);

            if ($scheduleChanged) {
                $targetDoctorId = (int) ($validated['doctor_id'] ?? $appointment->doctor_id);
                $targetServiceId = (int) ($validated['service_id'] ?? $appointment->service_id);
                $currentDateStr = $appointment->appointment_date instanceof Carbon
                    ? $appointment->appointment_date->format('Y-m-d')
                    : Carbon::parse((string) $appointment->appointment_date)->format('Y-m-d');
                $targetDateStr = $validated['appointment_date'] ?? $currentDateStr;
                $targetStartInput = $validated['start_time'] ?? substr((string) $appointment->start_time, 0, 5);

                $doctor = Doctor::where('id', $targetDoctorId)->lockForUpdate()->firstOrFail();
                if (! $doctor->isActive()) {
                    throw ValidationException::withMessages([
                        'doctor_id' => ['Dokter yang dipilih sedang tidak aktif.'],
                    ]);
                }

                $service = Service::findOrFail($targetServiceId);
                $date = Carbon::parse($targetDateStr);

                if (! $this->bookingService->doctorWorksOn($doctor, $date)) {
                    throw ValidationException::withMessages([
                        'appointment_date' => ['Dokter tidak berpraktik pada hari '.$date->locale('id')->isoFormat('dddd')],
                    ]);
                }

                $startTime = Carbon::parse($targetDateStr.' '.$targetStartInput.':00');
                $endTime = $startTime->copy()->addMinutes($service->duration_minutes ?? 60);

                $workStart = Carbon::parse($targetDateStr.' '.($doctor->work_start_time ?? '09:00:00'));
                $workEnd = Carbon::parse($targetDateStr.' '.($doctor->work_end_time ?? '17:00:00'));

                if ($startTime->lt($workStart) || $endTime->gt($workEnd)) {
                    throw ValidationException::withMessages([
                        'start_time' => ['Jam yang dipilih berada di luar jam operasional praktik dokter ('.$doctor->work_start_time.' - '.$doctor->work_end_time.').'],
                    ]);
                }

                $startTimeStr = $startTime->format('H:i:s');
                $endTimeStr = $endTime->format('H:i:s');

                if (! in_array($appointment->status, AppointmentStatus::releasedValues(), true)) {
                    $collision = Appointment::where('doctor_id', $doctor->id)
                        ->where('id', '!=', $appointment->id)
                        ->whereDate('appointment_date', $targetDateStr)
                        ->whereNotIn('status', AppointmentStatus::releasedValues())
                        ->where('start_time', '<', $endTimeStr)
                        ->where('end_time', '>', $startTimeStr)
                        ->lockForUpdate()
                        ->exists();

                    if ($collision) {
                        throw ValidationException::withMessages([
                            'start_time' => ['Slot jadwal jam ini sudah diambil oleh pasien lain. Silakan pilih jam atau dokter lain.'],
                        ]);
                    }
                }

                $appointment->doctor_id = $doctor->id;
                $appointment->service_id = $service->id;
                $appointment->appointment_date = $targetDateStr;
                $appointment->start_time = $startTimeStr;
                $appointment->end_time = $endTimeStr;
            }

            if (isset($validated['consultation_mode'])) {
                $appointment->consultation_mode = $validated['consultation_mode'];
            }
            foreach (['doctor_notes', 'diagnosis', 'treatment_plan', 'prescription'] as $clinicalField) {
                if (array_key_exists($clinicalField, $validated)) {
                    $appointment->{$clinicalField} = $validated[$clinicalField];
                }
            }

            $appointment->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'Detail appointment berhasil diperbarui.',
            'data' => $appointment->load(['patient', 'doctor', 'service', 'statusHistories']),
        ]);
    }

    /**
     * Delete appointment.
     */
    public function destroy(int $id): JsonResponse
    {
        $appointment = Appointment::findOrFail($id);
        $rawPhoto = $appointment->getRawOriginal('photo_url');

        if (is_string($rawPhoto) && str_starts_with($rawPhoto, Appointment::PHOTO_DIRECTORY.'/')) {
            Storage::disk(Appointment::PHOTO_DISK)->delete($rawPhoto);
        }

        $appointment->delete();

        return response()->json([
            'success' => true,
            'message' => 'Appointment berhasil dihapus.',
        ]);
    }
}
