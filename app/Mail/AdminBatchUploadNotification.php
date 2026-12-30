<?php

namespace App\Mail;

use App\Models\FileUpload;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AdminBatchUploadNotification extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     *
     * @param Collection|SupportCollection $fileUploads Collection of uploaded file models.
     * @param User $user The user who uploaded the files.
     */
    public function __construct(
        public Collection|SupportCollection $fileUploads,
        public User $user
    ) {
        //
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $count = $this->fileUploads->count();

        return new Envelope(
            subject: trans_choice('messages.admin_batch_upload_subject', $count, [
                'count'    => $count,
                'userName' => $this->user->name,
                'app_name' => config('app.name'),
            ]),
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.batch-upload-notification', // New view file needed
            with: [
                'fileUploads' => $this->fileUploads, // Pass the whole collection
                'userName' => $this->user->name,
                'userEmail' => $this->user->email,
                'virusScanEnabled' => (bool) config('filesecurity.clamav.enabled'),
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
