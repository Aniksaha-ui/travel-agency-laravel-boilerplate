<?php

namespace App\Repository\Services\Visa;

use App\Constants\ApiResponseStatus;
use App\Constants\BookingStatus;
use App\Constants\BookingType;
use App\Constants\NotificationType;
use App\Constants\PaymentForOnline;
use App\Constants\VisaApplicationStatus;
use App\Constants\VisaDocumentVerificationStatus;
use App\Constants\VisaPaymentStatus;
use App\Helpers\admin\FileManageHelper;
use App\Repository\Services\Notification\NotificationService;
use App\Repository\Services\SSLPayment\SSLPaymentService;
use App\Repository\Services\Users\BookingService;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class VisaApplicationService
{
    private $notificationService;
    private $sslPayment;
    private $bookingService;

    public function __construct(NotificationService $notificationService, SSLPaymentService $sslPayment, BookingService $bookingService)
    {
        $this->notificationService = $notificationService;
        $this->sslPayment = $sslPayment;
        $this->bookingService = $bookingService;
    }

    public function getPublicCountries($page, $search)
    {
        try {
            $query = DB::table('visa_countries')->where('is_active', 1);

            if (!empty($search)) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('name', 'like', '%' . $search . '%')
                        ->orWhere('nationality_name', 'like', '%' . $search . '%')
                        ->orWhere('iso_code', 'like', '%' . $search . '%');
                });
            }

            $countries = $query->orderBy('display_order', 'asc')
                ->orderBy('name', 'asc')
                ->paginate(20, ['id', 'name', 'slug', 'iso_code', 'nationality_name'], 'page', $page);

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $countries,
                'message' => $countries->total() > 0 ? 'Visa countries retrieved successfully' : 'No visa countries found',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getPublicCountries error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa countries',
            ];
        }
    }

    public function getPublicPackages($page, $search, $visaCountryId, $visaType)
    {
        try {
            $query = DB::table('visa_packages as vp')
                ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
                ->where('vp.is_active', 1)
                ->where('vc.is_active', 1)
                ->select(
                    'vp.id',
                    'vp.title',
                    'vp.visa_type',
                    'vp.fee',
                    'vp.currency',
                    'vp.processing_days',
                    'vp.entry_type',
                    'vp.stay_validity_days',
                    'vp.description',
                    'vc.id as visa_country_id',
                    'vc.name as country_name',
                    'vc.slug as country_slug',
                    'vc.iso_code as country_iso_code'
                );

            if (!empty($search)) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('vp.title', 'like', '%' . $search . '%')
                        ->orWhere('vp.visa_type', 'like', '%' . $search . '%')
                        ->orWhere('vc.name', 'like', '%' . $search . '%');
                });
            }

            if (!empty($visaCountryId)) {
                $query->where('vp.visa_country_id', $visaCountryId);
            }

            if (!empty($visaType)) {
                $query->where('vp.visa_type', $visaType);
            }

            $packages = $query->orderBy('vc.name', 'asc')
                ->orderBy('vp.processing_days', 'asc')
                ->paginate(10, ['*'], 'page', $page);

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $packages,
                'message' => $packages->total() > 0 ? 'Visa packages retrieved successfully' : 'No visa packages found',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getPublicPackages error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa packages',
            ];
        }
    }

    public function getPublicPackageById($id)
    {
        try {
            $package = $this->getPackagePayload($id, true);

            if (!$package) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa package not found',
                ];
            }

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $package,
                'message' => 'Visa package retrieved successfully',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getPublicPackageById error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa package',
            ];
        }
    }

    public function apply($userId, $data)
    {
        DB::beginTransaction();

        try {
            $user = DB::table('users')->where('id', $userId)->first();
            if (!$user) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'User not found',
                ];
            }

            $packageId = $data['visa_package_id'] ?? $data['visa_type_id'] ?? null;
            if (!$packageId) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'A visa package is required',
                ];
            }

            $packageQuery = DB::table('visa_packages as vp')
                ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
                ->where('vp.id', $packageId)
                ->select(
                    'vp.*',
                    'vc.id as country_id',
                    'vc.name as country_name',
                    'vc.is_active as country_is_active'
                );

            if (!empty($data['country_id'])) {
                $packageQuery->where('vc.id', $data['country_id']);
            }

            $package = $packageQuery->first();
            if (!$package || (int) $package->is_active !== 1 || (int) $package->country_is_active !== 1) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Selected visa package is not available',
                ];
            }

            // If neither booking_id nor package_booking_id is provided, create a booking
            $bookingId = $this->resolveBookingIdFromPayload($data, $userId);
            if (empty($bookingId) && empty($data['package_booking_id'])) {
                // Create a new booking for this visa application
                $bookingId = DB::table('bookings')->insertGetId([
                    'user_id' => $userId,
                    'status' => BookingStatus::PENDING,
                    'booking_type' => BookingType::VISA,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (!empty($bookingId)) {
                $bookingAlreadyUsed = DB::table('visa_applications')
                    ->where('booking_id', $bookingId)
                    ->exists();

                if ($bookingAlreadyUsed) {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => 'A visa application already exists for the selected booking',
                    ];
                }
            }

            $applicationNo = $this->generateApplicationNo();
            $passportNo = trim((string) ($data['passport_no'] ?? $data['passport_number'] ?? ''));
            if ($passportNo === '') {
                $passportNo = substr('DRAFT-' . $applicationNo, 0, 50);
            }

            $applicationId = DB::table('visa_applications')->insertGetId([
                'user_id' => $user->id,
                'visa_package_id' => $package->id,
                'booking_id' => $bookingId,
                'application_no' => $applicationNo,
                'full_name' => $data['full_name'] ?? ($user->name ?: 'Pending Applicant'),
                'email' => $data['email'] ?? $user->email,
                'phone' => $data['phone'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'nationality' => $data['nationality'] ?? null,
                'present_address' => $data['present_address'] ?? ($data['address'] ?? null),
                'travel_purpose' => $data['travel_purpose'] ?? ($data['remarks'] ?? null),
                'travel_date' => $data['travel_date'] ?? null,
                'passport_no' => $passportNo,
                'passport_issue_date' => $data['passport_issue_date'] ?? null,
                'passport_expiry_date' => $data['passport_expiry_date'] ?? ($data['passport_expiry'] ?? null),
                'country_name_snapshot' => $package->country_name,
                'visa_type_snapshot' => $package->visa_type,
                'fee_snapshot' => $package->fee,
                'currency_snapshot' => $package->currency,
                'processing_days_snapshot' => $package->processing_days,
                'status' => VisaApplicationStatus::DRAFT,
                'payment_status' => VisaPaymentStatus::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->addStatusLog($applicationId, null, VisaApplicationStatus::DRAFT, $user->id, 'Visa application draft created');

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => 'Visa application draft created successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService apply error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to create visa application',
            ];
        }
    }

    public function updateUserApplication($userId, $applicationId, $data)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::userEditable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Only draft or document-pending visa applications can be updated',
                ];
            }

            $updateData = [
                'updated_at' => now(),
            ];

            $packageId = $data['visa_package_id'] ?? $data['visa_type_id'] ?? null;
            if ($packageId !== null) {
                $packageQuery = DB::table('visa_packages as vp')
                    ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
                    ->where('vp.id', $packageId)
                    ->select(
                        'vp.*',
                        'vc.id as country_id',
                        'vc.name as country_name',
                        'vc.is_active as country_is_active'
                    );

                if (!empty($data['country_id'])) {
                    $packageQuery->where('vc.id', $data['country_id']);
                }

                $package = $packageQuery->first();
                if (!$package || (int) $package->is_active !== 1 || (int) $package->country_is_active !== 1) {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => 'Selected visa package is not available',
                    ];
                }

                $updateData['visa_package_id'] = $package->id;
                $updateData['country_name_snapshot'] = $package->country_name;
                $updateData['visa_type_snapshot'] = $package->visa_type;
                $updateData['fee_snapshot'] = $package->fee;
                $updateData['currency_snapshot'] = $package->currency;
                $updateData['processing_days_snapshot'] = $package->processing_days;
            }

            if (array_key_exists('booking_id', $data) || array_key_exists('package_booking_id', $data)) {
                $bookingId = $this->resolveBookingIdFromPayload($data, $userId);

                if ($bookingId && DB::table('visa_applications')
                    ->where('booking_id', $bookingId)
                    ->where('id', '!=', $applicationId)
                    ->exists()) {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => 'A visa application already exists for the selected booking',
                    ];
                }

                $updateData['booking_id'] = $bookingId;
            }

            if (array_key_exists('remarks', $data)) {
                $updateData['travel_purpose'] = $data['remarks'];
            }

            DB::table('visa_applications')->where('id', $applicationId)->update($updateData);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => 'Visa application updated successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService updateUserApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to update visa application',
            ];
        }
    }

    public function deleteUserApplication($userId, $applicationId)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::userDeletable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Only draft visa applications can be deleted',
                ];
            }

            $documents = DB::table('visa_application_documents')
                ->where('visa_application_id', $applicationId)
                ->get();

            foreach ($documents as $document) {
                if (!empty($document->file_path)) {
                    FileManageHelper::deleteFile($document->file_path);
                }
            }

            DB::table('visa_applications')->where('id', $applicationId)->delete();

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => [],
                'message' => 'Visa application deleted successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService deleteUserApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to delete visa application',
            ];
        }
    }

    public function storeApplicantInfo($userId, $data)
    {
        return $this->saveApplicantInfo(
            $userId,
            $data['visa_application_id'] ?? null,
            $data,
            'Visa applicant information added successfully',
            'VisaApplicationService storeApplicantInfo error'
        );
    }

    public function updateApplicantInfo($userId, $applicationId, $data)
    {
        return $this->saveApplicantInfo(
            $userId,
            $applicationId,
            $data,
            'Visa applicant information updated successfully',
            'VisaApplicationService updateApplicantInfo error'
        );
    }

    public function deleteApplicantInfo($userId, $applicationId)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::userEditable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Applicant information can only be removed from editable applications',
                ];
            }

            $user = DB::table('users')->where('id', $userId)->first();

            DB::table('visa_applications')->where('id', $applicationId)->update([
                'full_name' => $user->name ?? 'Pending Applicant',
                'email' => $user->email ?? null,
                'phone' => null,
                'date_of_birth' => null,
                'gender' => null,
                'nationality' => null,
                'present_address' => null,
                'passport_no' => substr('DRAFT-' . $application->application_no, 0, 50),
                'passport_issue_date' => null,
                'passport_expiry_date' => null,
                'status' => VisaApplicationStatus::DRAFT,
                'submitted_at' => null,
                'updated_at' => now(),
            ]);

            if ($application->status !== VisaApplicationStatus::DRAFT) {
                $this->addStatusLog($applicationId, $application->status, VisaApplicationStatus::DRAFT, $userId, 'Applicant information removed');
            }

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => [],
                'message' => 'Visa applicant information deleted successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService deleteApplicantInfo error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to delete visa applicant information',
            ];
        }
    }

    public function getUserApplications($userId, $page, $status, $search)
    {
        try {
            $query = $this->applicationListingQuery()->where('va.user_id', $userId);

            if (!empty($status)) {
                $query->where('va.status', $status);
            }

            if (!empty($search)) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('va.application_no', 'like', '%' . $search . '%')
                        ->orWhere('va.passport_no', 'like', '%' . $search . '%')
                        ->orWhere('vp.title', 'like', '%' . $search . '%')
                        ->orWhere('vc.name', 'like', '%' . $search . '%');
                });
            }

            $applications = $query->orderBy('va.id', 'desc')
                ->paginate(10, ['*'], 'page', $page);

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $applications,
                'message' => $applications->total() > 0 ? 'Visa applications retrieved successfully' : 'No visa applications found',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getUserApplications error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa applications',
            ];
        }
    }

    public function getUserApplicationById($userId, $applicationId)
    {
        return $this->getOwnedApplicationPayload($userId, $applicationId);
    }

    public function uploadDocuments($applicationId, $userId, $data, $files)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (empty($files)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'No files uploaded',
                ];
            }

            $documentKeys = $data['document_keys'] ?? [];
            $documentLabels = $data['document_labels'] ?? [];
            $uploadedDocuments = [];

            foreach ($files as $index => $file) {
                $documentKey = $documentKeys[$index] ?? null;
                $documentLabel = $documentLabels[$index] ?? $documentKey;

                $requiredDocument = null;
                if ($documentKey) {
                    $requiredDocument = DB::table('visa_package_required_documents')
                        ->where('visa_package_id', $application->visa_package_id)
                        ->where('document_key', $documentKey)
                        ->first();
                }

                $filePath = FileManageHelper::uploadFileUnderCurrentDate(
                    'visas/applications/' . $applicationId . '/documents',
                    $file
                );

                $documentId = DB::table('visa_application_documents')->insertGetId([
                    'visa_application_id' => $applicationId,
                    'visa_package_required_document_id' => $requiredDocument->id ?? null,
                    'uploaded_by' => $userId,
                    'document_key' => $documentKey ?? 'document_' . ($index + 1),
                    'document_label' => $requiredDocument->document_label ?? ($documentLabel ?: 'Document ' . ($index + 1)),
                    'original_name' => $file->getClientOriginalName(),
                    'file_path' => $filePath,
                    'mime_type' => $file->getClientMimeType(),
                    'file_size' => $file->getSize(),
                    'verification_status' => VisaDocumentVerificationStatus::PENDING,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $uploadedDocuments[] = DB::table('visa_application_documents')->where('id', $documentId)->first();
            }

            DB::table('visa_applications')->where('id', $applicationId)->update([
                'updated_at' => now(),
            ]);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $uploadedDocuments,
                'message' => 'Visa application documents uploaded successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService uploadDocuments error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to upload visa documents',
            ];
        }
    }

    public function uploadDocument($userId, $data, $file)
    {
        try {
            $applicationId = $data['visa_application_id'] ?? null;
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::userEditable(), true)) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Documents can only be uploaded for editable applications',
                ];
            }

            $documentType = $data['document_type'] ?? 'Document';
            $response = $this->uploadDocuments($applicationId, $userId, [
                'document_keys' => [Str::slug($documentType, '_')],
                'document_labels' => [$documentType],
            ], [$file]);

            if ($response['status'] !== ApiResponseStatus::SUCCESS) {
                return $response;
            }

            $document = $response['data'][0] ?? null;
            if ($document && array_key_exists('remarks', $data)) {
                DB::table('visa_application_documents')
                    ->where('id', $document->id)
                    ->update([
                        'remarks' => $data['remarks'],
                        'updated_at' => now(),
                    ]);

                $document = DB::table('visa_application_documents')->where('id', $document->id)->first();
            }

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyDocumentPayload($document),
                'message' => 'Visa document uploaded successfully',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService uploadDocument error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to upload visa document',
            ];
        }
    }

    public function updateDocument($userId, $documentId, $data, $file = null)
    {
        DB::beginTransaction();

        try {
            $document = DB::table('visa_application_documents as vad')
                ->join('visa_applications as va', 'vad.visa_application_id', '=', 'va.id')
                ->where('vad.id', $documentId)
                ->where('va.user_id', $userId)
                ->select('vad.*', 'va.status as application_status')
                ->first();

            if (!$document) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa document not found',
                ];
            }

            if (!in_array($document->application_status, VisaApplicationStatus::userEditable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Only documents from editable applications can be updated',
                ];
            }

            $updateData = [
                'updated_at' => now(),
                'verification_status' => VisaDocumentVerificationStatus::PENDING,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ];

            if (array_key_exists('document_type', $data)) {
                $updateData['document_key'] = Str::slug($data['document_type'], '_');
                $updateData['document_label'] = $data['document_type'];
            }

            if (array_key_exists('remarks', $data)) {
                $updateData['remarks'] = $data['remarks'];
            }

            if ($file) {
                if (!empty($document->file_path)) {
                    FileManageHelper::deleteFile($document->file_path);
                }

                $updateData['file_path'] = FileManageHelper::uploadFileUnderCurrentDate(
                    'visas/applications/' . $document->visa_application_id . '/documents',
                    $file
                );
                $updateData['original_name'] = $file->getClientOriginalName();
                $updateData['mime_type'] = $file->getClientMimeType();
                $updateData['file_size'] = $file->getSize();
            }

            DB::table('visa_application_documents')->where('id', $documentId)->update($updateData);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyDocumentPayload(DB::table('visa_application_documents')->where('id', $documentId)->first()),
                'message' => 'Visa document updated successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService updateDocument error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to update visa document',
            ];
        }
    }

    public function deleteDocument($userId, $documentId)
    {
        DB::beginTransaction();

        try {
            $document = DB::table('visa_application_documents as vad')
                ->join('visa_applications as va', 'vad.visa_application_id', '=', 'va.id')
                ->where('vad.id', $documentId)
                ->where('va.user_id', $userId)
                ->select('vad.*', 'va.status as application_status')
                ->first();

            if (!$document) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa document not found',
                ];
            }

            if (!in_array($document->application_status, VisaApplicationStatus::userEditable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Only documents from editable applications can be deleted',
                ];
            }

            if (!empty($document->file_path)) {
                FileManageHelper::deleteFile($document->file_path);
            }

            DB::table('visa_application_documents')->where('id', $documentId)->delete();

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => [],
                'message' => 'Visa document deleted successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService deleteDocument error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to delete visa document',
            ];
        }
    }

    public function submitApplication($userId, $applicationId, $remarks = null)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::submittable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Only draft or document-pending applications can be submitted',
                ];
            }

            if (empty($application->full_name) || empty($application->passport_no) || Str::startsWith($application->passport_no, 'DRAFT-')) {

                Log::info('Visa application ' . $application->full_name . ' Passport: ' . $application->passport_no, [
                    'application_id' => $applicationId,
                    'full_name' => $application->full_name,
                    'passport_no' => $application->passport_no,
                ]);
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Please complete applicant information before submitting the visa application',
                ];
            }

            $requiredDocumentKeys = DB::table('visa_package_required_documents')
                ->where('visa_package_id', $application->visa_package_id)
                ->where('is_required', 1)
                ->pluck('document_key')
                ->toArray();

            $uploadedDocumentKeys = DB::table('visa_application_documents')
                ->where('visa_application_id', $applicationId)
                ->pluck('document_key')
                ->unique()
                ->values()
                ->toArray();

            $missingDocuments = array_values(array_diff($requiredDocumentKeys, $uploadedDocumentKeys));
            if (!empty($missingDocuments)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [
                        'missing_documents' => $missingDocuments,
                    ],
                    'message' => 'Please upload all required visa documents before submitting',
                ];
            }

            DB::table('visa_applications')->where('id', $applicationId)->update([
                'status' => VisaApplicationStatus::SUBMITTED,
                'submitted_at' => now(),
                'updated_at' => now(),
            ]);

            $this->addStatusLog(
                $applicationId,
                $application->status,
                VisaApplicationStatus::SUBMITTED,
                $userId,
                $remarks ?: 'Visa application submitted'
            );

            $updatedApplication = $this->getApplicationPayload($applicationId);

            $this->notificationService->send(
                $userId,
                NotificationType::VISA,
                'Visa application submitted',
                'Your visa application ' . $application->application_no . ' has been submitted successfully.',
                $applicationId
            );
            $this->notificationService->sendToAdmins(
                NotificationType::VISA,
                'New visa application',
                "{$application->application_no} from {$application->full_name} is ready for review.",
                $applicationId
            );

            DB::commit();

            $updatedApplication = $this->normalizeLegacyApplicationPayload($updatedApplication);
            if ($updatedApplication) {
                $updatedApplication->applied_at = $updatedApplication->submitted_at;
            }

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $updatedApplication,
                'message' => 'Visa application submitted successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService submitApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to submit visa application',
            ];
        }
    }

    public function pay($userId, $applicationId, $paymentInfo)
    {
        try {
            $user = DB::table('users')->where('id', $userId)->first();
            if (!$user) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'User not found',
                ];
            }

            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            $response = $this->initiatePayment($applicationId, $user, $paymentInfo);
            if ($response['status'] !== ApiResponseStatus::SUCCESS) {
                return $response;
            }

            if (is_array($response['data'])) {
                $response['data']['visa_payment_id'] = $response['data']['payment_id'] ?? null;
                $response['data']['amount'] = $paymentInfo['amount'] ?? null;
                $response['data']['payment_status'] = isset($response['data']['redirected_url'])
                    ? VisaPaymentStatus::PENDING
                    : VisaPaymentStatus::PAID;
            }

            return $response;
        } catch (Exception $exception) {
            Log::error('VisaApplicationService pay error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to process visa payment',
            ];
        }
    }

    public function myApplications($userId, $page, $search, $status)
    {
        $response = $this->getUserApplications($userId, $page, $status, $search);

        if ($response['status'] === ApiResponseStatus::SUCCESS && method_exists($response['data'], 'getCollection')) {
            $response['data']->setCollection(
                $response['data']->getCollection()->map(function ($application) {
                    return $this->normalizeLegacyApplicationSummary($application);
                })
            );
        }

        if ($response['status'] === ApiResponseStatus::SUCCESS) {
            $response['message'] = $response['data']->total() > 0
                ? 'Visa application list retrieved successfully'
                : 'No visa applications found';
        }

        return $response;
    }

    public function getMyApplicationById($userId, $applicationId)
    {
        $response = $this->getUserApplicationById($userId, $applicationId);

        if ($response['status'] === ApiResponseStatus::SUCCESS) {
            $response['data'] = $this->normalizeLegacyApplicationPayload($response['data']);
        }

        return $response;
    }

    public function initiatePayment($applicationId, $user, $paymentInfo)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $user->id)
                ->lockForUpdate() // a double click must not pay twice
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if ($application->payment_status === VisaPaymentStatus::PAID) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application payment is already completed',
                ];
            }

            if ($application->status === VisaApplicationStatus::REJECTED) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Rejected applications cannot be paid',
                ];
            }

            if ((float) $paymentInfo['amount'] !== (float) $application->fee_snapshot) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Payment amount must match the visa fee',
                ];
            }

            $isOnlinePayment = (int) DB::table('payment_method_config')
                ->where('payment_for', PaymentForOnline::VISA)
                ->value('online_payment') === 1;

            $bookingId = $this->createOrReuseBooking(
                $application,
                $user->id,
                $isOnlinePayment ? BookingStatus::PENDING : BookingStatus::PAID
            );

            if ((int) $application->booking_id !== (int) $bookingId) {
                DB::table('visa_applications')->where('id', $applicationId)->update([
                    'booking_id' => $bookingId,
                    'updated_at' => now(),
                ]);
            }

            // A retry reuses the unpaid payment, so reports do not count the booking twice.
            DB::table('payments')->updateOrInsert(['booking_id' => $bookingId], [
                'amount' => $paymentInfo['amount'],
                'payment_method' => $paymentInfo['payment_method'],
                'bkash' => $paymentInfo['bkash'] ?? null,
                'nagad' => $paymentInfo['nagad'] ?? null,
                'card' => $paymentInfo['card'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $paymentId = DB::table('payments')->where('booking_id', $bookingId)->value('id');

            $transactionReference = strtoupper(Str::random(12));
            $transactionId = DB::table('transactions')->insertGetId([
                'payment_id' => $paymentId,
                'transaction_reference' => $transactionReference,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('visa_applications')->where('id', $applicationId)->update([
                'payment_status' => VisaPaymentStatus::PENDING,
                'updated_at' => now(),
            ]);

            if ($isOnlinePayment) {
                $postData = [
                    'total_amount' => $paymentInfo['amount'],
                    'currency' => 'BDT',
                    'tran_id' => $transactionId,
                    'success_url' => route('visa.payment.success'),
                    'ipn_url' => route('visa.payment.success'),
                    'fail_url' => URL::signedRoute('visa.payment.fail', ['application' => $applicationId]),
                    'cancel_url' => URL::signedRoute('visa.payment.cancel', ['application' => $applicationId]),
                    'emi_option' => 0,
                    'cus_name' => $application->full_name,
                    'cus_email' => $application->email ?? $user->email,
                    'cus_add1' => $application->present_address ?? 'Dhaka, Bangladesh',
                    'cus_city' => 'Dhaka',
                    'cus_state' => 'Dhaka',
                    'cus_postcode' => '1200',
                    'cus_country' => 'Bangladesh',
                    'cus_phone' => $application->phone ?? '0000000000',
                    'shipping_method' => 'NO',
                    'product_name' => 'Visa Application #' . $application->application_no,
                    'product_category' => 'Visa',
                    'product_profile' => 'general',
                ];

                $initPayment = $this->sslPayment->initSSLTransaction($postData);
                if ($initPayment['status'] !== 'success') {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => $initPayment['message'] ?? 'Failed to initialize online payment',
                    ];
                }

                DB::commit();

                return [
                    'status' => ApiResponseStatus::SUCCESS,
                    'data' => [
                        'application_id' => $applicationId,
                        'booking_id' => $bookingId,
                        'payment_id' => $paymentId,
                        'transaction_id' => $transactionId,
                        'transaction_reference' => $transactionReference,
                        'redirected_url' => $initPayment['url'],
                    ],
                    'message' => 'Visa payment initialized successfully',
                ];
            }

            $this->bookingService->creditCompanyAccount($user->id, $paymentInfo, $transactionReference, 'visa application');
            DB::table('bookings')->where('id', $bookingId)->update([
                'status' => BookingStatus::PAID,
                'updated_at' => now(),
            ]);

            DB::table('visa_applications')->where('id', $applicationId)->update([
                'payment_status' => VisaPaymentStatus::PAID,
                'updated_at' => now(),
            ]);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => [
                    'application_id' => $applicationId,
                    'booking_id' => $bookingId,
                    'payment_id' => $paymentId,
                    'transaction_id' => $transactionId,
                    'transaction_reference' => $transactionReference,
                ],
                'message' => 'Visa payment completed successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService initiatePayment error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to process visa payment',
            ];
        }
    }

    /**
     * @return string the page to send the customer to
     */
    public function handlePaymentSuccess($valId)
    {
        $failedUrl = $this->buildFrontendUrl('/visa-applications?payment=' . VisaPaymentStatus::FAILED);

        try {
            $verified = $this->sslPayment->verifyPayment($valId);
            $payment = $verified ? $this->bookingService->confirmPayment($verified) : null;

            // Not paid when the booking was cancelled first: then the money is queued as a refund.
            if (!$payment || DB::table('bookings')->where('id', $payment->booking_id)->value('status') !== BookingStatus::PAID) {
                return $failedUrl;
            }

            $application = DB::table('visa_applications')->where('booking_id', $payment->booking_id)->first();
            if (!$application) {
                return $failedUrl;
            }

            DB::table('visa_applications')
                ->where('id', $application->id)
                ->where('payment_status', '!=', VisaPaymentStatus::PAID)
                ->update(['payment_status' => VisaPaymentStatus::PAID, 'updated_at' => now()]);

            return $this->buildFrontendUrl('/visa-applications/' . $application->id . '?payment=success');
        } catch (Exception $exception) {
            Log::error('VisaApplicationService handlePaymentSuccess error: ' . $exception->getMessage());

            return $failedUrl;
        }
    }

    /**
     * @param int|null $applicationId null when the callback was not signed by us
     * @return string the page to send the customer to
     */
    public function handlePaymentFailure($applicationId, $paymentStatus)
    {
        try {
            $application = DB::table('visa_applications')->where('id', $applicationId)->first();

            // Only a pending payment can fail. A late callback must not touch one that succeeded.
            $updated = $application && DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('payment_status', VisaPaymentStatus::PENDING)
                ->update(['payment_status' => $paymentStatus, 'updated_at' => now()]);

            if ($updated) {
                $this->notificationService->send(
                    $application->user_id,
                    NotificationType::VISA,
                    'Visa payment ' . $paymentStatus,
                    'Your visa payment for application ' . $application->application_no . ' is marked as ' . $paymentStatus . '.',
                    $applicationId
                );
            }
        } catch (Exception $exception) {
            Log::error('VisaApplicationService handlePaymentFailure error: ' . $exception->getMessage());
        }

        return $this->buildFrontendUrl('/visa-applications?payment=' . $paymentStatus);
    }

    public function getApplications($page, $search, $status, $visaCountryId, $visaTypeId = null, $assignedTo = null)
    {
        return $this->getAdminApplications($page, $search, $status, $visaCountryId, null, $visaTypeId, $assignedTo);
    }

    public function getApplicationById($applicationId)
    {
        return $this->getAdminApplicationById($applicationId);
    }

    public function adminUpdateApplication($applicationId, $data)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')->where('id', $applicationId)->first();
            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            $updateData = [
                'updated_at' => now(),
            ];

            $packageId = $data['visa_package_id'] ?? $data['visa_type_id'] ?? null;
            if ($packageId !== null || array_key_exists('country_id', $data)) {
                $packageQuery = DB::table('visa_packages as vp')
                    ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
                    ->where('vp.id', $packageId ?? $application->visa_package_id)
                    ->select(
                        'vp.*',
                        'vc.id as country_id',
                        'vc.name as country_name',
                        'vc.is_active as country_is_active'
                    );

                if (!empty($data['country_id'])) {
                    $packageQuery->where('vc.id', $data['country_id']);
                }

                $package = $packageQuery->first();
                if (!$package || (int) $package->is_active !== 1 || (int) $package->country_is_active !== 1) {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => 'Selected visa package is not available',
                    ];
                }

                $updateData['visa_package_id'] = $package->id;
                $updateData['country_name_snapshot'] = $package->country_name;
                $updateData['visa_type_snapshot'] = $package->visa_type;
                $updateData['fee_snapshot'] = $package->fee;
                $updateData['currency_snapshot'] = $package->currency;
                $updateData['processing_days_snapshot'] = $package->processing_days;
            }

            if (array_key_exists('booking_id', $data) || array_key_exists('package_booking_id', $data)) {
                $bookingId = $this->resolveBookingIdFromPayload($data, $application->user_id);

                if ($bookingId && DB::table('visa_applications')
                    ->where('booking_id', $bookingId)
                    ->where('id', '!=', $applicationId)
                    ->exists()) {
                    DB::rollBack();

                    return [
                        'status' => ApiResponseStatus::FAILED,
                        'data' => [],
                        'message' => 'A visa application already exists for the selected booking',
                    ];
                }

                $updateData['booking_id'] = $bookingId;
            }

            if (array_key_exists('remarks', $data)) {
                $updateData['admin_note'] = $data['remarks'];
            }

            if (array_key_exists('assigned_to', $data) && Schema::hasColumn('visa_applications', 'assigned_to')) {
                $updateData['assigned_to'] = $data['assigned_to'];
            }

            DB::table('visa_applications')->where('id', $applicationId)->update($updateData);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => 'Visa application updated successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService adminUpdateApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to update visa application',
            ];
        }
    }

    public function deleteAdminApplication($applicationId)
    {
        DB::beginTransaction();

        try {
            $application = DB::table('visa_applications')->where('id', $applicationId)->first();
            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            $documents = DB::table('visa_application_documents')
                ->where('visa_application_id', $applicationId)
                ->get();

            foreach ($documents as $document) {
                if (!empty($document->file_path)) {
                    FileManageHelper::deleteFile($document->file_path);
                }
            }

            DB::table('visa_applications')->where('id', $applicationId)->delete();

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => [],
                'message' => 'Visa application deleted successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService deleteAdminApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to delete visa application',
            ];
        }
    }

    public function assignApplication($adminId, $data)
    {
        DB::beginTransaction();

        try {
            $applicationId = $data['visa_application_id'] ?? null;
            $officerId = $data['officer_id'] ?? null;

            $application = DB::table('visa_applications')->where('id', $applicationId)->first();
            $officer = DB::table('users')->where('id', $officerId)->first();

            if (!$application || !$officer) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application or officer not found',
                ];
            }

            $assignmentNote = 'Assigned to ' . $officer->name;
            if (!empty($data['remarks'])) {
                $assignmentNote .= ': ' . $data['remarks'];
            }

            $updateData = [
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('visa_applications', 'assigned_to')) {
                $updateData['assigned_to'] = $officerId;
            }

            if (!empty($data['remarks']) || !Schema::hasColumn('visa_applications', 'assigned_to')) {
                $updateData['admin_note'] = $assignmentNote;
            }

            DB::table('visa_applications')->where('id', $applicationId)->update($updateData);
            $this->addStatusLog($applicationId, $application->status, $application->status, $adminId, $assignmentNote);

            $this->notificationService->send(
                $officerId,
                NotificationType::VISA,
                'Visa application assigned',
                'Visa application ' . $application->application_no . ' has been assigned to you.',
                $applicationId
            );

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => 'Visa application assigned successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService assignApplication error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to assign visa application',
            ];
        }
    }

    public function verifyDocument($adminId, $data)
    {
        return $this->reviewDocument(
            $data['visa_document_id'] ?? null,
            $adminId,
            $data['status'] ?? null,
            $data['remarks'] ?? null
        );
    }

    public function getPrintableApplication($applicationId)
    {
        return $this->getAdminApplicationById($applicationId);
    }

    public function getAdminApplications($page, $search, $status, $visaCountryId, $userId = null, $visaTypeId = null, $assignedTo = null)
    {
        try {
            $query = $this->applicationListingQuery();

            if (!empty($search)) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('va.application_no', 'like', '%' . $search . '%')
                        ->orWhere('va.passport_no', 'like', '%' . $search . '%')
                        ->orWhere('u.name', 'like', '%' . $search . '%')
                        ->orWhere('u.email', 'like', '%' . $search . '%')
                        ->orWhere('vc.name', 'like', '%' . $search . '%')
                        ->orWhere('vp.title', 'like', '%' . $search . '%');
                });
            }

            if (!empty($status)) {
                $query->where('va.status', $status);
            }

            if (!empty($visaCountryId)) {
                $query->where('vc.id', $visaCountryId);
            }

            if (!empty($userId)) {
                $query->where('u.id', $userId);
            }

            if (!empty($visaTypeId)) {
                $query->where('vp.id', $visaTypeId);
            }

            if (!empty($assignedTo) && Schema::hasColumn('visa_applications', 'assigned_to')) {
                $query->where('va.assigned_to', $assignedTo);
            }

            $applications = $query->orderBy('va.id', 'desc')
                ->paginate(10, ['*'], 'page', $page);

            $applications->setCollection(
                $applications->getCollection()->map(function ($application) {
                    return $this->normalizeLegacyApplicationSummary($application);
                })
            );

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $applications,
                'message' => $applications->total() > 0 ? 'Visa applications retrieved successfully' : 'No visa applications found',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getAdminApplications error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa applications',
            ];
        }
    }

    public function getAdminApplicationById($applicationId)
    {
        try {
            $application = $this->getApplicationPayload($applicationId);

            if (!$application) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($application),
                'message' => 'Visa application retrieved successfully',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getAdminApplicationById error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa application',
            ];
        }
    }

    public function reviewDocument($documentId, $adminId, $verificationStatus, $remarks)
    {
        DB::beginTransaction();

        try {
            $document = DB::table('visa_application_documents')->where('id', $documentId)->first();
            if (!$document) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa document not found',
                ];
            }

            DB::table('visa_application_documents')->where('id', $documentId)->update([
                'verification_status' => $verificationStatus,
                'reviewed_by' => $adminId,
                'remarks' => $remarks,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            $application = DB::table('visa_applications')->where('id', $document->visa_application_id)->first();
            if ($application) {
                $this->notificationService->send(
                    $application->user_id,
                    NotificationType::VISA,
                    'Visa document reviewed',
                    'One of your visa documents for application ' . $application->application_no . ' was marked as ' . $verificationStatus . '.',
                    $application->id
                );
            }

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => DB::table('visa_application_documents')->where('id', $documentId)->first(),
                'message' => 'Visa document reviewed successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService reviewDocument error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to review visa document',
            ];
        }
    }

    public function updateStatus($applicationId, $adminId = null, $newStatus = null, $note = null)
    {
        if (is_array($adminId)) {
            $payload = $adminId;
            $adminId = $applicationId;
            $applicationId = $payload['visa_application_id'] ?? null;
            $newStatus = $payload['status'] ?? null;
            $note = $payload['remarks'] ?? null;
        }

        DB::beginTransaction();

        try {
            if (!$applicationId || !$adminId || !$newStatus) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application, admin and status are required',
                ];
            }

            $application = DB::table('visa_applications')->where('id', $applicationId)->first();
            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            $updateData = [
                'status' => $newStatus,
                'admin_note' => $note,
                'updated_at' => now(),
            ];

            if ($newStatus === VisaApplicationStatus::APPROVED) {
                $updateData['approved_at'] = now();
            }

            if ($newStatus === VisaApplicationStatus::REJECTED) {
                $updateData['rejected_at'] = now();
            }

            DB::table('visa_applications')->where('id', $applicationId)->update($updateData);
            $this->addStatusLog($applicationId, $application->status, $newStatus, $adminId, $note);

            $this->notificationService->send(
                $application->user_id,
                NotificationType::VISA,
                'Visa status updated',
                'Your visa application ' . $application->application_no . ' status is now ' . $newStatus . '.',
                $applicationId
            );

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => 'Visa application status updated successfully',
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error('VisaApplicationService updateStatus error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to update visa application status',
            ];
        }
    }

    private function createOrReuseBooking($application, $userId, $status)
    {
        // The application can be linked to a trip or package booking. Those have their own payment, so leave them alone.
        $booking = DB::table('bookings')
            ->where('id', $application->booking_id)
            ->where('booking_type', BookingType::VISA)
            ->where('status', BookingStatus::PENDING);

        if ($application->booking_id && $booking->exists()) {
            $booking->update(['status' => $status, 'updated_at' => now()]);

            return $application->booking_id;
        }

        return DB::table('bookings')->insertGetId([
            'user_id' => $userId,
            'status' => $status,
            'booking_type' => BookingType::VISA,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addStatusLog($applicationId, $oldStatus, $newStatus, $changedBy, $note)
    {
        DB::table('visa_application_status_logs')->insert([
            'visa_application_id' => $applicationId,
            'changed_by' => $changedBy,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function applicationListingQuery()
    {
        $hasAssignedToColumn = Schema::hasColumn('visa_applications', 'assigned_to');

        $query = DB::table('visa_applications as va')
            ->join('visa_packages as vp', 'va.visa_package_id', '=', 'vp.id')
            ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
            ->join('users as u', 'va.user_id', '=', 'u.id');

        if ($hasAssignedToColumn) {
            $query->leftJoin('users as assigned_user', 'va.assigned_to', '=', 'assigned_user.id');
        }

        $selects = [
            'va.id',
            'va.application_no',
            'va.full_name',
            'va.email',
            'va.phone',
            'va.passport_no',
            'va.travel_date',
            'va.status',
            'va.payment_status',
            'va.fee_snapshot',
            'va.currency_snapshot',
            'va.created_at',
            'va.updated_at',
            'vp.id as visa_package_id',
            'vp.title as package_title',
            'vp.visa_type',
            'vc.id as visa_country_id',
            'vc.name as country_name',
            'u.id as user_id',
            'u.name as user_name',
            'u.email as user_email',
        ];

        if ($hasAssignedToColumn) {
            $selects[] = 'va.assigned_to';
            $selects[] = 'assigned_user.name as assigned_officer_name';
        }

        return $query->select($selects);
    }

    private function saveApplicantInfo($userId, $applicationId, $data, $successMessage, $logContext)
    {
        DB::beginTransaction();

        try {
            if (!$applicationId) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application is required',
                ];
            }

            $application = DB::table('visa_applications')
                ->where('id', $applicationId)
                ->where('user_id', $userId)
                ->first();

            if (!$application) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            if (!in_array($application->status, VisaApplicationStatus::userEditable(), true)) {
                DB::rollBack();

                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Applicant information can only be updated for editable applications',
                ];
            }

            $updateData = [
                'updated_at' => now(),
            ];

            if (array_key_exists('full_name', $data)) {
                $updateData['full_name'] = $data['full_name'];
            }

            if (array_key_exists('passport_number', $data)) {
                $updateData['passport_no'] = $data['passport_number'];
            }

            if (array_key_exists('passport_issue_date', $data)) {
                $updateData['passport_issue_date'] = $data['passport_issue_date'];
            }

            if (array_key_exists('passport_expiry', $data)) {
                $updateData['passport_expiry_date'] = $data['passport_expiry'];
            }

            if (array_key_exists('passport_expiry_date', $data)) {
                $updateData['passport_expiry_date'] = $data['passport_expiry_date'];
            }

            if (array_key_exists('date_of_birth', $data)) {
                $updateData['date_of_birth'] = $data['date_of_birth'];
            }

            if (array_key_exists('nationality', $data)) {
                $updateData['nationality'] = $data['nationality'];
            }

            if (array_key_exists('phone', $data)) {
                $updateData['phone'] = $data['phone'];
            }

            if (array_key_exists('email', $data)) {
                $updateData['email'] = $data['email'];
            }

            if (array_key_exists('address', $data)) {
                $updateData['present_address'] = $data['address'];
            }

            DB::table('visa_applications')->where('id', $applicationId)->update($updateData);

            DB::commit();

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $this->normalizeLegacyApplicationPayload($this->getApplicationPayload($applicationId)),
                'message' => $successMessage,
            ];
        } catch (Exception $exception) {
            DB::rollBack();
            Log::error($logContext . ': ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to save visa applicant information',
            ];
        }
    }

    private function getOwnedApplicationPayload($userId, $applicationId)
    {
        try {
            $application = $this->getApplicationPayload($applicationId);

            if (!$application || (int) $application->user_id !== (int) $userId) {
                return [
                    'status' => ApiResponseStatus::FAILED,
                    'data' => [],
                    'message' => 'Visa application not found',
                ];
            }

            return [
                'status' => ApiResponseStatus::SUCCESS,
                'data' => $application,
                'message' => 'Visa application retrieved successfully',
            ];
        } catch (Exception $exception) {
            Log::error('VisaApplicationService getOwnedApplicationPayload error: ' . $exception->getMessage());

            return [
                'status' => ApiResponseStatus::FAILED,
                'data' => [],
                'message' => 'Failed to retrieve visa application',
            ];
        }
    }

    private function resolveBookingIdFromPayload($data, $userId)
    {
        if (!empty($data['booking_id'])) {
            return DB::table('bookings')->where('id', $data['booking_id'])->where('user_id', $userId)->value('id');
        }

        if (empty($data['package_booking_id'])) {
            return null;
        }

        return DB::table('package_bookings')->where('id', $data['package_booking_id'])->where('user_id', $userId)->value('booking_id');
    }

    private function getApplicationPayload($applicationId)
    {
        $hasAssignedToColumn = Schema::hasColumn('visa_applications', 'assigned_to');

        $query = DB::table('visa_applications as va')
            ->join('visa_packages as vp', 'va.visa_package_id', '=', 'vp.id')
            ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
            ->join('users as u', 'va.user_id', '=', 'u.id')
            ->leftJoin('users as result_user', 'va.result_uploaded_by', '=', 'result_user.id')
            ->where('va.id', $applicationId);

        if ($hasAssignedToColumn) {
            $query->leftJoin('users as assigned_user', 'va.assigned_to', '=', 'assigned_user.id');
        }

        $selects = [
            'va.*',
            'u.id as user_id',
            'vp.title as package_title',
            'vp.visa_type as package_visa_type',
            'vp.description as package_description',
            'vp.eligibility as package_eligibility',
            'vc.name as country_name',
            'vc.slug as country_slug',
            'vc.iso_code as country_iso_code',
            'u.name as user_name',
            'u.email as user_email',
            'result_user.name as result_uploaded_by_name',
        ];

        if ($hasAssignedToColumn) {
            $selects[] = 'va.assigned_to';
            $selects[] = 'assigned_user.name as assigned_officer_name';
        }

        $application = $query->select($selects)->first();

        if ($application) {
            $application->required_documents = DB::table('visa_package_required_documents')
                ->where('visa_package_id', $application->visa_package_id)
                ->orderBy('sort_order', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $application->documents = DB::table('visa_application_documents as vad')
                ->leftJoin('users as uploader', 'vad.uploaded_by', '=', 'uploader.id')
                ->leftJoin('users as reviewer', 'vad.reviewed_by', '=', 'reviewer.id')
                ->where('vad.visa_application_id', $applicationId)
                ->orderBy('vad.id', 'asc')
                ->select(
                    'vad.*',
                    'uploader.name as uploaded_by_name',
                    'reviewer.name as reviewed_by_name'
                )
                ->get();

            $application->status_logs = DB::table('visa_application_status_logs as vasl')
                ->leftJoin('users as changed_user', 'vasl.changed_by', '=', 'changed_user.id')
                ->where('vasl.visa_application_id', $applicationId)
                ->orderBy('vasl.id', 'asc')
                ->select(
                    'vasl.*',
                    'changed_user.name as changed_by_name'
                )
                ->get();

            if ($application->booking_id) {
                $application->payments = DB::table('payments as p')
                    ->leftJoin('transactions as t', 'p.id', '=', 't.payment_id')
                    ->where('p.booking_id', $application->booking_id)
                    ->orderBy('p.id', 'desc')
                    ->select(
                        'p.*',
                        't.id as transaction_id',
                        't.transaction_reference'
                    )
                    ->get();
            } else {
                $application->payments = [];
            }
        }

        return $application;
    }

    private function normalizeLegacyApplicationSummary($application)
    {
        if (!$application) {
            return $application;
        }

        $application->country_id = $application->country_id ?? ($application->visa_country_id ?? null);
        $application->visa_type_id = $application->visa_type_id ?? ($application->visa_package_id ?? null);
        $application->visa_name = $application->visa_name
            ?? ($application->package_visa_type ?? ($application->visa_type ?? null));
        $application->remarks = $application->remarks ?? ($application->travel_purpose ?? null);

        if (!property_exists($application, 'assigned_officer_name')) {
            $application->assigned_officer_name = null;
        }

        return $application;
    }

    private function normalizeLegacyApplicationPayload($application)
    {
        $application = $this->normalizeLegacyApplicationSummary($application);

        if (!$application) {
            return $application;
        }

        $application->applied_at = $application->applied_at ?? ($application->submitted_at ?? null);
        $application->applicant_info = (object) [
            'full_name' => $application->full_name ?? null,
            'passport_number' => $application->passport_no ?? null,
            'passport_expiry' => $application->passport_expiry_date ?? null,
            'date_of_birth' => $application->date_of_birth ?? null,
            'nationality' => $application->nationality ?? null,
            'phone' => $application->phone ?? null,
            'email' => $application->email ?? null,
            'address' => $application->present_address ?? null,
        ];

        if (isset($application->documents) && is_iterable($application->documents)) {
            $application->documents = collect($application->documents)
                ->map(function ($document) {
                    return $this->normalizeLegacyDocumentPayload($document);
                })
                ->values();
        }

        if (isset($application->payments) && is_iterable($application->payments)) {
            $application->payments = collect($application->payments)
                ->map(function ($payment) use ($application) {
                    if (!property_exists($payment, 'payment_status')) {
                        $payment->payment_status = $application->payment_status ?? null;
                    }

                    return $payment;
                })
                ->values();
        }

        return $application;
    }

    private function normalizeLegacyDocumentPayload($document)
    {
        if (!$document) {
            return $document;
        }

        $document->document_type = $document->document_type ?? ($document->document_label ?? null);
        $document->status = $document->status ?? ($document->verification_status ?? null);

        return $document;
    }

    private function getPackagePayload($packageId, $activeOnly = false)
    {
        $query = DB::table('visa_packages as vp')
            ->join('visa_countries as vc', 'vp.visa_country_id', '=', 'vc.id')
            ->where('vp.id', $packageId)
            ->select(
                'vp.*',
                'vc.name as country_name',
                'vc.slug as country_slug',
                'vc.iso_code as country_iso_code'
            );

        if ($activeOnly) {
            $query->where('vp.is_active', 1)->where('vc.is_active', 1);
        }

        $package = $query->first();

        if ($package) {
            $package->required_documents = DB::table('visa_package_required_documents')
                ->where('visa_package_id', $packageId)
                ->orderBy('sort_order', 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        return $package;
    }

    private function generateApplicationNo()
    {
        do {
            $applicationNo = 'VISA-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
        } while (DB::table('visa_applications')->where('application_no', $applicationNo)->exists());

        return $applicationNo;
    }

    private function buildFrontendUrl($path)
    {
        $frontendUrl = rtrim((string) env('FRONTEND_URL', ''), '/');

        if ($frontendUrl === '') {
            return '/' . ltrim($path, '/');
        }

        return $frontendUrl . '/' . ltrim($path, '/');
    }
}
