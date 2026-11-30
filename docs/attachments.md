# Attachments and native file uploads

[Documentation home](../README.md)

## Use the attachment tray

Ask the assistant to prepare a create or edit draft, including an upload-only draft. Expand **Assign files to fields** in the draft card. Each eligible destination has a native Filament FileUpload control labelled with the field and its visibility. Drop files or browse, wait for the upload indicator to finish, check thumbnails and filenames, then choose **Review draft**. The same button opens the native form with the draft data and any files you assigned, or with just the draft data if no files were chosen. It does not navigate while an upload is pending or failed. Retry or remove a failed file before reviewing. The user can review or reorder an enabled gallery there before clicking the native save button.

For example, an item form can declare:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('main_image')->image()->required()
    ->disk('public')->directory('items/covers')->visibility('public');
FileUpload::make('attached_images')->image()->multiple()->reorderable()->maxFiles(6)
    ->disk('public')->directory('items/gallery')->visibility('public');
FileUpload::make('search_reference_images')->image()->multiple()
    ->disk('local')->directory('items/references')->visibility('private');
FileUpload::make('documents')->multiple()->acceptedFileTypes(['application/pdf'])
    ->disk('local')->directory('items/documents')->visibility('private');
```

Cast multiple-file attributes to arrays in the Eloquent model. Configure a private disk with a private root and `'visibility' => 'private'` for private destinations. Filament 5.12 explicitly sets public visibility for public fields and inherits the disk’s default on private writes. Configure Livewire’s temporary upload disk outside public web roots and public storage links, and run Laravel’s scheduler. Attachment handling needs no additional migration beyond the package setup. The package checks the assistant gate, prepare-change restriction, resource and record policy, field filter, and original panel, guard, actor and tenant scope. The multipart endpoint uses the panel’s authenticated tenant route group. Configure the panel with session and CSRF middleware as for other authenticated forms.

The server stages at most ten files per submission, up to 12 MiB each, subject to PHP, web server, Livewire and native field limits. Exceptionally long filenames may exceed the temporary filesystem component limit. Filament validates the field's MIME, size and count rules both at handoff and on the native form. New gallery files follow existing paths in submitted order. Occupied single-file destinations must be changed directly on the native form. Uploaded bytes, filenames, storage paths and preview URLs never enter an assistant tool call. The tray uses Livewire temporary uploads for FilePond feedback. The browser then sends the selected original files in one CSRF-protected multipart POST. The server validates them against the mounted destination fields and creates the draft-owned temporary copies. Account for both transfers when setting request limits. Refresh Filament’s published assets after upgrading with `php artisan filament:assets`.

On native review, staged PNG, JPEG, GIF, WebP and AVIF images have session-authorized, non-cacheable previews. Other allowed types show their filename and size. Their authorized URL returns a binary attachment with MIME sniffing disabled, including for HTML and SVG. Preview access rechecks the draft owner, panel, tenant, expiry, record and field authorization. The native Save action is still required for final storage. Livewire manages its ordinary temporary uploads; the assistant manages only its draft-owned copies.

The assistant's form description reports visible, writable upload fields, without file contents or paths, and distinguishes uploads supported in the draft from uploads that must be completed during native review. This description does not enable new upload destinations.

Only top-level stock writable FileUpload fields with native storage and randomized naming are eligible. Custom components, preserved/custom filenames, browser image editing, configured crop/resize, hidden or disabled fields, and sensitive field names stay in the native uploader. A checked-out record that changed or a draft older than 30 minutes requires a fresh draft. Attaching files replaces the proposal with a new native-review draft, including on resources that support confirmed chat saves. Text-only proposals retain their existing workflow.

**Discard attachment draft** on the review page invalidates the draft and deletes its staged uploads. Leaving the page simply abandons the review. The hourly scheduler removes expired, package-signed files from Livewire’s temporary directory. Final storage paths and unrelated temporary uploads are outside that cleanup.

## Private destinations and native review

For a private field on Laravel’s stock local disk, set the disk’s default file visibility to `private`, keep private file permissions owner-only (normally `0600`), and provision the disk root outside the public directory and public storage links. Use a destination directory without symlinks. The assistant checks the configured and resolved disk when listing destinations, staging uploads, opening the form and saving. Changing the destination disk or visibility invalidates a pending handoff.

For a remote or custom disk, the application owner must independently verify private object access, default write permissions and serving policy. Then list that specific disk in the published assistant configuration. Add this entry to the existing configuration array:

```php
// In config/filament-ai-assistant.php, keep the other entries.
return [
    'trusted_private_attachment_disks' => ['private_item_references'],
];
```

This list is empty by default. An explicit public disk name, public default visibility or non-private configured ACL disqualifies the disk. Standard local disks must pass the local checks even when listed. The package cannot inspect cloud bucket policies or external web server aliases. When a destination is ineligible, use the native uploader.

Livewire’s signed component snapshot identifies an attachment review across requests. Native save requires the matching session review and unexpired owning draft, current authorization, and the original field assignment for each remaining staged upload. Removing or reordering files and adding ordinary files with the native uploader are supported. If a review expires or its session entry is evicted, open a fresh draft.
