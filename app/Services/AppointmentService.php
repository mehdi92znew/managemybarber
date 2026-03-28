<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AppointmentService
{
    public function createAppointment($data, $creatorShopId)
    {
        // 1. Calculate End Time and Total Price
        $startTime = Carbon::parse($data['start_time']);
        $services = Service::whereIn('id', $data['service_ids'])->get();
        $totalDuration = isset($data['total_duration']) ? (int) $data['total_duration'] : (int) $services->sum('duration_minutes');
        $totalPrice = isset($data['total_price']) ? $data['total_price'] : $services->sum('price');
        $endTime = $startTime->copy()->addMinutes($totalDuration);
        $barberId = $data['barber_id'];

        // 2. Create Customer and Appointment in a Transaction
        return DB::transaction(function () use ($data, $creatorShopId, $barberId, $startTime, $endTime, $totalPrice, $services) {
            
            // Double Booking Check inside transaction to minimize race condition
            if ($this->hasConflicts($barberId, $startTime, $endTime)) {
                throw new \Exception('This time slot is already booked for the selected barber.');
            }

            // Handle Customer Creation inside transaction
            $customerId = $data['customer_id'] ?? null;
            if (!$customerId && !empty($data['new_customer_name'])) {
                $customer = Customer::create([
                    'shop_id' => $creatorShopId,
                    'name' => $data['new_customer_name'],
                    'phone' => $data['new_customer_phone'] ?? null,
                ]);
                $customerId = $customer->id;
            }

            $appointment = Appointment::create([
                'shop_id' => $creatorShopId,
                'barber_id' => $barberId,
                'customer_id' => $customerId,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'status' => 'scheduled',
                'total_price' => $totalPrice,
                'notes' => $data['notes'] ?? null,
            ]);

            // Attach Services
            foreach ($services as $service) {
                $appointment->services()->attach($service->id, ['price_at_time' => $service->price]);
            }

            return $appointment;
        });
    }

    public function updateTime(Appointment $appointment, $startTime, $endTime)
    {
        $start = Carbon::parse($startTime);
        $end = Carbon::parse($endTime);

        if ($this->hasConflicts($appointment->barber_id, $start, $end, $appointment->id)) {
            throw new \Exception('This time slot is already booked.');
        }

        $appointment->update([
            'start_time' => $start,
            'end_time' => $end,
        ]);

        return $appointment;
    }

    public function updateAppointment(Appointment $appointment, $data)
    {
        return DB::transaction(function () use ($appointment, $data) {
            // Update basic info
            $updateData = [];
            if (array_key_exists('barber_id', $data)) $updateData['barber_id'] = $data['barber_id'];
            if (array_key_exists('notes', $data)) $updateData['notes'] = $data['notes'];
            if (array_key_exists('status', $data)) $updateData['status'] = $data['status'];
            if (array_key_exists('payment_status', $data)) $updateData['payment_status'] = $data['payment_status'];

            // Handle start time & duration (end_time) changes
            if (isset($data['start_time'])) {
                $updateData['start_time'] = Carbon::parse($data['start_time']);
                
                $totalDuration = isset($data['total_duration']) ? (int) $data['total_duration'] : null;
                if ($totalDuration === null) {
                     // fallback to services duration if start_time changed without duration
                     if (isset($data['service_ids'])) {
                         $totalDuration = (int) Service::whereIn('id', $data['service_ids'])->sum('duration_minutes');
                     } elseif ($appointment->services()->exists()) {
                         $totalDuration = (int) $appointment->services()->sum('duration_minutes');
                     } else {
                         // Fallback to existing duration
                         $totalDuration = $appointment->start_time->diffInMinutes($appointment->end_time);
                     }
                }
                $updateData['end_time'] = Carbon::parse($data['start_time'])->addMinutes($totalDuration);
            } elseif (isset($data['total_duration'])) {
                $updateData['end_time'] = Carbon::parse($appointment->start_time)->addMinutes((int) $data['total_duration']);
            }

            // Conflict Check for Updates
            $chkBarberId = $updateData['barber_id'] ?? $appointment->barber_id;
            $chkStartTime = $updateData['start_time'] ?? $appointment->start_time;
            $chkEndTime = $updateData['end_time'] ?? $appointment->end_time;
            $chkStatus = $updateData['status'] ?? $appointment->status;

            if ($chkStatus !== 'cancelled') {
                if ($this->hasConflicts($chkBarberId, $chkStartTime, $chkEndTime, $appointment->id)) {
                    throw new \Exception('This time slot is already booked.');
                }
            }

            if (!empty($updateData)) {
                $appointment->update($updateData);
            }

            // Update services if provided
            if (isset($data['service_ids'])) {
                $services = Service::whereIn('id', $data['service_ids'])->get();
                $appointment->services()->detach();
                foreach ($services as $service) {
                    $appointment->services()->attach($service->id, ['price_at_time' => $service->price]);
                }
                
                // Recalculate total price based on NEW services if not overridden
                if (!isset($data['total_price'])) {
                    $appointment->update(['total_price' => $services->sum('price')]);
                }
            }

            // Manual price override
            if (isset($data['total_price'])) {
                $appointment->update(['total_price' => $data['total_price']]);
            }

            // Recalculate commission if the appointment is completed. 
            // If it was completed and is changed to scheduled, remove commission.
            $appointment->refresh();
            if ($appointment->status === 'completed') {
                $commissionService = new CommissionService();
                $commissionService->calculateAndRecord($appointment);
            } else {
                $appointment->update(['commission_amount' => 0]);
            }

            return $appointment;
        });
    }

    public function updateStatus(Appointment $appointment, $status, $paymentStatus = null, $totalPrice = null)
    {
        $data = ['status' => $status];
        if ($paymentStatus) $data['payment_status'] = $paymentStatus;
        if ($totalPrice !== null) $data['total_price'] = $totalPrice;

        $appointment->update($data);
        $appointment->refresh();

        if ($status === 'completed') {
            $commissionService = new CommissionService();
            $commissionService->calculateAndRecord($appointment);
            
            if ($paymentStatus === 'paid' || $paymentStatus === 'semi-paid') {
                $commissionService->recordPayment($appointment, 'cash', $paymentStatus); 
            }
        } else {
            $appointment->update(['commission_amount' => 0]);
        }

        return $appointment;
    }

    public function hasConflicts($barberId, $startTime, $endTime, $excludeAppointmentId = null)
    {
        $query = Appointment::where('barber_id', $barberId)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($startTime, $endTime) {
                $q->where('start_time', '<', $endTime)
                  ->where('end_time', '>', $startTime);
            });

        if ($excludeAppointmentId) {
            $query->where('id', '!=', $excludeAppointmentId);
        }

        return $query->exists();
    }
    
    public function getStatusColor($status, $paymentStatus = 'paid')
    {
        return match ($status) {
            'completed' => '#10B981', // green-500
            'cancelled' => '#EF4444', // red-500
            default => '#6366F1',     // indigo-500 (Professional Blue)
        };
    }
}
