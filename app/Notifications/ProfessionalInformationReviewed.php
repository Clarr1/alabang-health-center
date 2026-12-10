<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class ProfessionalInformationReviewed extends Notification
{
    public function __construct(public string $status, public ?string $title, public ?string $credentials) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{message: string, status: string, title: ?string, credentials: ?string} */
    public function toArray(object $notifiable): array
    {
        return [
            'message' => 'Your professional information was '.$this->status.'.',
            'status' => $this->status,
            'title' => $this->title,
            'credentials' => $this->credentials,
        ];
    }
}
