<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'hotel_id' => $this->hotel_id,
            'room_id' => $this->room_id,
            'reservation_id' => $this->reservation_id,
            'stay_id' => $this->stay_id,
            'guest_id' => $this->guest_id,
            'assigned_to_team_id' => $this->assigned_to_team_id,
            'assigned_to_user_id' => $this->assigned_to_user_id,
            'task_category_id' => $this->task_category_id,
            'created_by_user_id' => $this->created_by_user_id,
            'title' => $this->title,
            'description' => $this->description,
            'created_by' => $this->created_by,
            // Read-only: why a guest-related task exists (escalation,
            // service_request, maintenance_request, room_change_request,
            // cancellation_request, booking_follow_up). Set by the concierge.
            'guest_signal' => $this->guest_signal,
            // Read-only: see_memories or forget_memory when the guest asked
            // about what is remembered of them, else null (spec 053).
            'memory_request' => $this->memoryRequest(),
            // Read-only: the booking a cancellation request is about. What the
            // guest was told is on the booking, as guest_update (spec 048).
            'booking_id' => $this->booking_id,
            // Read-only: whether the guest was told how the request ended,
            // how, or why not (SPEC-007). Null until the request closes.
            'guest_notice_status' => $this->guest_notice_status,
            'guest_notice_channel' => $this->guest_notice_channel,
            'guest_notice_reason' => $this->guest_notice_reason,
            'guest_notice_at' => $this->guest_notice_at,
            'status' => $this->status,
            'priority' => $this->priority,
            'due_date' => $this->due_date,
            // Read-only, set by housekeeping and maintenance (SPEC-030/035).
            'housekeeping_kind' => $this->housekeeping_kind,
            'cleaning_reason' => $this->cleaning_reason,
            'inspection_result' => $this->inspection_result,
            'inspection_note' => $this->inspection_note,
            'source_task_id' => $this->source_task_id,
            'completed_at' => $this->completed_at,
            'hotel' => HotelResource::make($this->whenLoaded('hotel')),
            'room' => RoomResource::make($this->whenLoaded('room')),
            'reservation' => ReservationResource::make($this->whenLoaded('reservation')),
            'guest' => GuestResource::make($this->whenLoaded('guest')),
            'assigned_to_team' => TeamResource::make($this->whenLoaded('assignedToTeam')),
            'assigned_to_user' => UserResource::make($this->whenLoaded('assignedToUser')),
            'task_category' => TaskCategoryResource::make($this->whenLoaded('taskCategory')),
            'created_by_user' => UserResource::make($this->whenLoaded('createdByUser')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
