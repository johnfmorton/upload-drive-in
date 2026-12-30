<x-mail::message>
# {{ __('messages.admin_batch_upload_heading') }}

{{ trans_choice('messages.admin_batch_upload_body_intro', $fileUploads->count(), ['count' => $fileUploads->count(), 'userName' => $userName, 'userEmail' => $userEmail]) }}

@unless($virusScanEnabled)
<x-mail::panel>
**{{ __('messages.admin_batch_upload_not_scanned_heading') }}** {{ trans_choice('messages.admin_batch_upload_not_scanned_body', $fileUploads->count()) }}
</x-mail::panel>

@endunless
## {{ __('messages.uploaded_files_details') }}:

@foreach($fileUploads as $file)

@include('emails.admin._batch-file-details', ['file' => $file, 'loop' => $loop])

@if(!$loop->last)

---

@endif
@endforeach

{{ __('messages.email_signature') }},<br>
{{ config('app.name') }}
</x-mail::message>
