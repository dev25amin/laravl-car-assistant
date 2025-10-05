<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeCarConditionJob;
use App\Jobs\DiagnoseProblemJob;
use App\Models\CarInfo;
use App\Models\CarAnalysis;
use App\Services\GeminiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;

class ApiCarAssistantController extends Controller
{
    private GeminiService $geminiService;
    private $geminiApiKey = 'AIzaSyBBr5Yc4VD7Rakv0_FHSug4r0YyVAcCx5A';
    private $geminiApiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent';

    public function __construct(GeminiService $geminiService)
    {
        $this->geminiService = $geminiService;
        $this->middleware('auth:sanctum'); // استخدام Sanctum للـ API
    }

    /**
     * Get dashboard data and statistics
     */
    public function index(): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $carInfo = CarInfo::where('user_id', $userId)->latest()->first();
            
            // Statistics for the current user
            $analysisCount = CarAnalysis::where('user_id', $userId)->count();
            $conditionAnalysisCount = CarAnalysis::where('user_id', $userId)
                ->where('analysis_type', 'condition_analysis')->count();
            $problemDiagnosisCount = CarAnalysis::where('user_id', $userId)

                ->where('analysis_type', 'problem_diagnosis')->count();
            
            $recentAnalyses = CarAnalysis::where('user_id', $userId)
                ->with('carInfo')
                ->orderBy('created_at', 'desc')
                ->limit(5)
                ->get()
                ->map(function ($analysis) {
                    return [
                        'id' => $analysis->id,
                        'analysis_type' => $analysis->analysis_type,
                        'status' => $analysis->status ?? 'completed',
                        'analysis_result' => Str::limit($analysis->analysis_result, 100),
'created_at' => $analysis->created_at->format('Y-m-d H:i:s'),
                        'car_info' => $analysis->carInfo ? [
                            'car_brand' => $analysis->carInfo->car_brand,
                            'car_model' => $analysis->carInfo->car_model,
                            'car_year' => $analysis->carInfo->car_year,
                        ] : null
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => [
                    'car_info' => $carInfo,
                    'statistics' => [
                        'total_analyses' => $analysisCount,
                        'condition_analyses' => $conditionAnalysisCount,
                        'problem_diagnoses' => $problemDiagnosisCount
                    ],
                    'recent_analyses' => $recentAnalyses
                ]
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error getting dashboard data: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في استرجاع البيانات'
            ], 500);
        }
    }

    /**
     * Get current car info
     */
    public function getCarInfo(): JsonResponse
    {
        try {
            $userId = Auth::id();
            $carInfo = CarInfo::where('user_id', $userId)->latest()->first();
            
            return response()->json([
                'success' => true,
                'data' => $carInfo
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error getting car info: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في استرجاع معلومات السيارة'
            ], 500);
        }
    }

    /**
     * Save or update car information with Queue support
     */
    public function saveCarInfo(Request $request): JsonResponse
    {
        $userId = Auth::id();
        
        // منع التكرار باستخدام معرف فريد للطلب
        $requestId = md5(serialize($request->all()) . time());
        $cacheKey = 'car_analysis_api_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300); // 5 دقائق

        try {
            $validatedData = $request->validate([
                'last_oil_change' => 'nullable|date',
                'current_mileage' => 'nullable|integer|min:0',
                'last_maintenance' => 'nullable|date',
                'fuel_level' => 'nullable|numeric|min:0|max:100',
                'notes' => 'nullable|string|max:1000',
                'car_brand' => 'nullable|string|max:100',
                'car_model' => 'nullable|string|max:100',
                'car_year' => 'nullable|integer|min:1900|max:' . (date('Y') + 1)
            ]);

            $result = DB::transaction(function () use ($validatedData, $cacheKey, $userId) {
                // البحث عن سجل موجود للمستخدم الحالي أو إنشاء جديد
                $existingCarInfo = CarInfo::where('user_id', $userId)->first();
                
                if ($existingCarInfo) {
                    $existingCarInfo->update($validatedData);
                    $carInfo = $existingCarInfo;
                } else {
                    $carInfo = CarInfo::create(array_merge($validatedData, ['user_id' => $userId]));
                }

                // التحقق من وجود تحليل حديث لنفس البيانات
                $recentAnalysis = CarAnalysis::where('user_id', $userId)
                    ->where('car_info_id', $carInfo->id)
                    ->where('analysis_type', 'condition_analysis')
                    ->where('status', 'completed')
                    ->where('created_at', '>=', now()->subMinutes(15))
                    ->first();

                if ($recentAnalysis) {
                    Cache::forget($cacheKey);
                    return [
                        'carInfo' => $carInfo,
                        'analysis' => $recentAnalysis->analysis_result,
                        'isNew' => false,
                        'analysisId' => $recentAnalysis->id,
                        'status' => 'completed'
                    ];
                }

                // إنشاء سجل تحليل بحالة pending
                $analysisRecord = CarAnalysis::create([
                    'user_id' => $userId,
                    'car_info_id' => $carInfo->id,
                    'analysis_type' => 'condition_analysis',
                    'input_data' => json_encode($validatedData, JSON_UNESCAPED_UNICODE),
                    'analysis_result' => 'جاري التحليل...',
                    'analysis_date' => now(),
                    'status' => 'pending'
                ]);

                // إرسال المهمة إلى Queue مع معرف السجل
                AnalyzeCarConditionJob::dispatch(
                    $analysisRecord->id, // إرسال معرف السجل بدلاً من معرف المستخدم
                    $validatedData
                )->onQueue('car_analysis');

                Cache::forget($cacheKey);

                return [
                    'carInfo' => $carInfo,
                    'analysis' => 'تم إرسال طلب التحليل، ستحصل على النتائج قريباً',
                    'isNew' => true,
                    'analysisId' => $analysisRecord->id,
                    'status' => 'pending'
                ];
            }, 3);

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ معلومات السيارة وإرسال طلب التحليل',
                'data' => [
                    'car_info' => $result['carInfo'],
                    'analysis' => $result['analysis'],
                    'is_new_analysis' => $result['isNew'],
                    'analysis_id' => $result['analysisId'],
                    'status' => $result['status']
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Cache::forget($cacheKey);
            return response()->json([
                'success' => false,
                'message' => 'خطأ في صحة البيانات المدخلة',
                'errors' => $e->errors()
            ], 422);
            
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('Error saving car info: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في حفظ المعلومات'
            ], 500);
        }
    }

    /**
     * Diagnose mechanical problems with image support and Queue
     */
    public function diagnoseProblem(Request $request): JsonResponse
    {
        $userId = Auth::id();
        
        $requestId = md5($request->input('problem_description', '') . time());
        $cacheKey = 'problem_diagnosis_api_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300); // 5 دقائق

        try {
            $validatedData = $request->validate([
                'problem_description' => 'required|string|min:10|max:2000',
                'problem_images.*' => 'nullable|image|mimes:jpeg,jpg,png,gif|max:5120',
            ]);

            $problemDescription = $validatedData['problem_description'];
            $carInfo = CarInfo::where('user_id', $userId)->latest()->first();
            
$carInfoArray = [];
            if ($carInfo) {
                $carInfoArray = [
                    'car_brand' => $carInfo->car_brand,
                    'car_model' => $carInfo->car_model,
                    'car_year' => $carInfo->car_year,
                    'current_mileage' => $carInfo->current_mileage,
                    'last_oil_change' => $carInfo->last_oil_change ? $carInfo->last_oil_change->format('Y-m-d') : null,
                    'last_maintenance' => $carInfo->last_maintenance ? $carInfo->last_maintenance->format('Y-m-d') : null,
                    'fuel_level' => $carInfo->fuel_level,
                    'notes' => $carInfo->notes
                ];
            }

            $result = DB::transaction(function () use ($problemDescription, $carInfoArray, $request, $carInfo, $cacheKey, $userId) {
                $imagePaths = [];
                if ($request->hasFile('problem_images')) {
                    foreach ($request->file('problem_images') as $image) {
                        $imagePath = $image->store('problem_images', 'public');
                        $imagePaths[] = $imagePath;
                    }
                }

                // إنشاء سجل التشخيص بحالة pending
                $analysisRecord = CarAnalysis::create([
                    'user_id' => $userId,
                    'car_info_id' => $carInfo ? $carInfo->id : null,
                    'analysis_type' => 'problem_diagnosis',
                    'input_data' => json_encode([
                        'problem_description' => $problemDescription,
                        'car_info' => $carInfoArray,
                        'has_images' => !empty($imagePaths)
                    ], JSON_UNESCAPED_UNICODE),
                    'analysis_result' => 'جاري التشخيص...',
                    'analysis_date' => now(),
                    'analysis_images' => !empty($imagePaths) ? json_encode($imagePaths, JSON_UNESCAPED_UNICODE) : null,
                    'status' => 'pending'
                ]);

                // إرسال المهمة إلى Queue مع معرف السجل
                DiagnoseProblemJob::dispatch(
                    $analysisRecord->id, // إرسال معرف السجل
                    $problemDescription,
                    $carInfoArray,
                    $imagePaths
                )->onQueue('car_diagnosis');

                Cache::forget($cacheKey);
                
                return [
                    'diagnosis' => 'تم إرسال طلب التشخيص، ستحصل على النتائج قريباً',
                    'uploaded_images' => count($imagePaths),
                    'image_paths' => $imagePaths,
                    'analysisId' => $analysisRecord->id,
                    'status' => 'pending'
                ];
            }, 3);

            return response()->json([
                'success' => true,
                'message' => 'تم إرسال طلب التشخيص بنجاح',
                'data' => [
                    'diagnosis' => $result['diagnosis'],
                    'uploaded_images_count' => $result['uploaded_images'],
                    'image_paths' => $result['image_paths'],
                    'analysis_id' => $result['analysisId'],
                    'status' => $result['status']
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Cache::forget($cacheKey);
            return response()->json([
                'success' => false,
                'message' => 'خطأ في صحة البيانات المدخلة',
                'errors' => $e->errors()
            ], 422);
            
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('Error diagnosing problem: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في تشخيص العطل'
            ], 500);
        }
    }

    /**
     * التحقق من حالة التحليل
     */
    public function checkAnalysisStatus($id): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $analysis = CarAnalysis::where('user_id', $userId)
                ->where('id', $id)
                ->first();

            if (!$analysis) {
                return response()->json([
                    'success' => false,
                    'message' => 'التحليل غير موجود'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $analysis->id,
                    'status' => $analysis->status ?? 'completed',
                    'result' => $analysis->analysis_result,
                    'analysis_type' => $analysis->analysis_type,
                    'created_at' => $analysis->created_at->format('Y-m-d H:i:s'),
                    'updated_at' => $analysis->updated_at->format('Y-m-d H:i:s')
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Error checking analysis status: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في التحقق من الحالة'
            ], 500);
        }
    }

    /**
     * الحصول على آخر التحليلات مع الحالة
     */
    public function getLatestAnalyses(): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $analyses = CarAnalysis::where('user_id', $userId)
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get(['id', 'analysis_type', 'status', 'analysis_result', 'created_at'])
                ->map(function ($analysis) {
                    return [
                        'id' => $analysis->id,
                        'type' => $analysis->analysis_type,
                        'status' => $analysis->status ?? 'completed',
                        'result' => ($analysis->status ?? 'completed') === 'completed' ? 
                                   Str::limit($analysis->analysis_result, 100) : 
                                   $analysis->analysis_result,
'created_at' => $analysis->created_at->format('Y-m-d H:i:s'),
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $analyses
            ]);

        } catch (\Exception $e) {
            Log::error('Error getting latest analyses: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في جلب التحليلات'
            ], 500);
        }
    }

    /**
     * إعادة تشغيل تحليل فاشل
     */
    public function retryAnalysis($id): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $analysis = CarAnalysis::where('user_id', $userId)
                ->where('id', $id)
                ->where('status', 'failed')
                ->first();

            if (!$analysis) {
                return response()->json([
                    'success' => false,
                    'message' => 'التحليل غير موجود أو ليس في حالة فشل'
                ], 404);
            }

            // تحديث الحالة إلى pending
            $analysis->update([
                'status' => 'pending',
                'analysis_result' => 'جاري إعادة المعالجة...'
            ]);

            // إعادة إرسال المهمة حسب نوع التحليل
            $inputData = json_decode($analysis->input_data, true);

            if ($analysis->analysis_type === 'condition_analysis') {
                AnalyzeCarConditionJob::dispatch(
                    $analysis->id, // إرسال معرف السجل
                    $inputData
                )->onQueue('car_analysis');
            } elseif ($analysis->analysis_type === 'problem_diagnosis') {
                $imagePaths = $analysis->analysis_images ? 
                             json_decode($analysis->analysis_images, true) : [];
                             
                DiagnoseProblemJob::dispatch(
                    $analysis->id, // إرسال معرف السجل
                    $inputData['problem_description'],
                    $inputData['car_info'] ?? [],
                    $imagePaths
                )->onQueue('car_diagnosis');
            }

            return response()->json([
                'success' => true,
                'message' => 'تم إعادة إرسال التحليل للمعالجة'
            ]);

        } catch (\Exception $e) {
            Log::error('Error retrying analysis: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في إعادة التشغيل'
            ], 500);
        }
    }

    /**
     * تحليل الصورة السريع باستخدام Gemini Vision API
     */
    public function quickImageAnalysis(Request $request): JsonResponse
    {
        $userId = Auth::id();
        
        $requestId = md5(time() . $userId);
        $cacheKey = 'quick_analysis_api_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300); // 5 دقائق

        try {
            $validatedData = $request->validate([
                'quick_image' => 'required|image|mimes:jpeg,jpg,png,gif|max:5120',
            ]);

            $result = DB::transaction(function () use ($validatedData, $cacheKey, $userId) {
                $imagePath = $validatedData['quick_image']->store('quick_analysis', 'public');

                // الحصول على معلومات السيارة إن وجدت
                $carInfo = CarInfo::where('user_id', $userId)->first();
                $carInfoId = $carInfo ? $carInfo->id : null;

                $inputData = [
                    'analysis_type' => 'quick_image_analysis',
                    'image_path' => $imagePath,
                    'timestamp' => now()->format('Y-m-d H:i:s')
                ];

                // إنشاء سجل التحليل بحالة pending
                $analysisRecord = CarAnalysis::create([
                    'user_id' => $userId,
                    'car_info_id' => $carInfoId,
                    'analysis_type' => 'quick_image_analysis',
                    'input_data' => json_encode($inputData, JSON_UNESCAPED_UNICODE),
                    'analysis_result' => 'جاري تحليل الصورة...',
                    'analysis_date' => now(),
                    'analysis_images' => json_encode([$imagePath], JSON_UNESCAPED_UNICODE),
                    'status' => 'pending'
                ]);

                // تحليل الصورة مباشرة (يمكن نقلها لـ Job لاحقاً)
                $analysisResult = $this->analyzeCarImage(storage_path('app/public/' . $imagePath));

                // تحديث النتيجة
                $analysisRecord->update([
                    'analysis_result' => $analysisResult,
                    'status' => 'completed'
                ]);

                Cache::forget($cacheKey);

                return [
                    'analysis' => $analysisResult,
                    'image_path' => $imagePath,
                    'analysisId' => $analysisRecord->id,
                    'status' => 'completed'
                ];
            }, 3);

            return response()->json([
                'success' => true,
                'message' => 'تم تحليل الصورة بنجاح',
                'data' => [
                    'analysis' => $result['analysis'],
                    'image_path' => $result['image_path'],
                    'analysis_id' => $result['analysisId'],
                    'status' => $result['status']
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Cache::forget($cacheKey);
            return response()->json([
                'success' => false,
                'message' => 'خطأ في صحة البيانات المدخلة',
                'errors' => $e->errors()
            ], 422);
            
        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('Error in quick image analysis: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في تحليل الصورة'
            ], 500);
        }
    }

    /**
     * Get analysis history with pagination
     */
    public function analysisHistory(Request $request): JsonResponse
    {
        try {
            $userId = Auth::id();
            $perPage = $request->input('per_page', 10);
            $analysisType = $request->input('type'); // 'condition_analysis' or 'problem_diagnosis'
            
            $query = CarAnalysis::where('user_id', $userId)->with('carInfo');
            
            if ($analysisType) {
                $query->where('analysis_type', $analysisType);
            }
            
            $analyses = $query->orderBy('created_at', 'desc')
                            ->paginate($perPage);
                            
            // تحسين البيانات المُرجعة
            $analyses->getCollection()->transform(function ($analysis) {
                return [
                    'id' => $analysis->id,
                    'analysis_type' => $analysis->analysis_type,
                    'status' => $analysis->status ?? 'completed',
                    'analysis_result' => Str::limit($analysis->analysis_result, 200),
                    'analysis_date' => $analysis->analysis_date,
'created_at' => $analysis->created_at->format('Y-m-d H:i:s'),
                    'has_images' => !empty($analysis->analysis_images),
                    'car_info' => $analysis->carInfo ? [
                        'car_brand' => $analysis->carInfo->car_brand,
                        'car_model' => $analysis->carInfo->car_model,
                        'car_year' => $analysis->carInfo->car_year,
                    ] : null
                ];
            });
            
            return response()->json([
                'success' => true,
                'data' => $analyses
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error getting analysis history: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في استرجاع سجل التحليلات'
            ], 500);
        }
    }

    /**
     * Show specific analysis details
     */
    public function showAnalysis(int $id): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $analysis = CarAnalysis::where('user_id', $userId)
                ->with('carInfo')
                ->findOrFail($id);
            
            // Parse JSON data
            $inputData = json_decode($analysis->input_data, true);
            $images = json_decode($analysis->analysis_images, true);
            
            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $analysis->id,
                    'analysis_type' => $analysis->analysis_type,
                    'status' => $analysis->status ?? 'completed',
                    'analysis_result' => $analysis->analysis_result,
                    'analysis_date' => $analysis->analysis_date,
                    'input_data' => $inputData,
                    'images' => $images,
                    'car_info' => $analysis->carInfo,
                    'created_at' => $analysis->created_at,
                    'updated_at' => $analysis->updated_at
                ]
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error showing analysis: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في استرجاع التحليل'
            ], 404);
        }
    }

    /**
     * Delete analysis
     */
    public function deleteAnalysis(int $id): JsonResponse
    {
        try {
            $userId = Auth::id();
            
            $analysis = CarAnalysis::where('user_id', $userId)->findOrFail($id);
            
            // Delete associated images if they exist
            if ($analysis->analysis_images) {
                $images = json_decode($analysis->analysis_images, true);
                if (is_array($images)) {
                    foreach ($images as $imagePath) {
                        Storage::disk('public')->delete($imagePath);
                    }
                }
            }
            
            $analysis->delete();
            
            return response()->json([
                'success' => true,
                'message' => 'تم حذف التحليل بنجاح'
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error deleting analysis: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ أثناء حذف التحليل'
            ], 500);
        }
    }

    /**
     * Test Gemini API connection
     */
    public function testGemini(): JsonResponse
    {
        try {
            $response = Http::timeout(10)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
                'contents' => [
                    [
                        'parts' => [
                            [
                                'text' => 'مرحبا، هذا اختبار للاتصال. يرجى الرد بكلمة "تم" فقط.'
                            ]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'maxOutputTokens' => 10,
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return response()->json([
                    'success' => true,
                    'message' => 'تم الاتصال بنجاح مع خدمة Gemini',
                    'response' => isset($data['candidates'][0]['content']['parts'][0]['text']) ? 
                                 $data['candidates'][0]['content']['parts'][0]['text'] : 'لا يوجد رد',
                    'status_code' => $response->status()
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'فشل في الاتصال مع خدمة Gemini',
                    'error' => $response->body(),
                    'status_code' => $response->status()
                ]);
            }

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في اختبار الاتصال: ' . $e->getMessage()
            ], 500);
        }
    }

    // Private helper methods
    
    /**
     * تشخيص المشاكل مع الصور باستخدام Gemini Vision API
     */
    private function diagnoseProblemWithImages($problemDescription, $carInfo, $imagePaths)
    {
        try {
            $contents = [];
            
            $prompt = $this->buildDiagnosisPrompt($problemDescription, $carInfo);
            
            $parts = [
                [
                    'text' => $prompt
                ]
            ];

            if (!empty($imagePaths)) {
                foreach ($imagePaths as $imagePath) {
                    $fullPath = storage_path('app/public/' . $imagePath);
                    
                    if (file_exists($fullPath)) {
                        $imageData = base64_encode(file_get_contents($fullPath));
                        $mimeType = mime_content_type($fullPath);
                        
                        $parts[] = [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => $imageData
                            ]
                        ];
                    }
                }
                
                $parts[] = [
                    'text' => "\n\nيرجى تحليل الصور المرفوعة وربطها بوصف المشكلة لتقديم تشخيص أكثر دقة."
                ];
            }

            $contents[] = [
                'parts' => $parts
            ];

            $response = Http::timeout(45)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
                'contents' => $contents,
                'generationConfig' => [
                    'temperature' => 0.7,
                    'topK' => 40,
                    'topP' => 0.95,
                    'maxOutputTokens' => 1024,
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                    return $data['candidates'][0]['content']['parts'][0]['text'];
                }
            }

            Log::error('Gemini API Response Error: ' . $response->body());
            return 'عذراً، حدث خطأ في الاتصال بخدمة الذكاء الاصطناعي. يرجى المحاولة مرة أخرى.';

        } catch (\Exception $e) {
            Log::error('Error diagnosing problem with images: ' . $e->getMessage());
            return 'حدث خطأ في التشخيص، يرجى المحاولة مرة أخرى.';
        }
    }

    /**
     * تحليل حالة السيارة مباشرة باستخدام Gemini API
     */
    private function analyzeCarConditionDirect($carInfo)
    {
        try {
            $prompt = $this->buildCarAnalysisPrompt($carInfo);
            
            $response = Http::timeout(30)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
                'contents' => [
                    [
                        'parts' => [
                            [
                                'text' => $prompt
                            ]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'temperature' => 0.7,
                    'topK' => 40,
                    'topP' => 0.95,
                    'maxOutputTokens' => 1024,
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                    return $data['candidates'][0]['content']['parts'][0]['text'];
                }
            }

            Log::error('Gemini API Response Error: ' . $response->body());
            return 'عذراً، حدث خطأ في الاتصال بخدمة الذكاء الاصطناعي. يرجى المحاولة مرة أخرى.';

        } catch (\Exception $e) {
            Log::error('Error analyzing car condition: ' . $e->getMessage());
            return 'حدث خطأ في التحليل، يرجى المحاولة مرة أخرى.';
        }
    }

    /**
     * تحليل صورة السيارة باستخدام Gemini Vision API
     */
    private function analyzeCarImage($imagePath)
    {
        try {
            $prompt = $this->buildQuickAnalysisPrompt();
            
            $imageData = base64_encode(file_get_contents($imagePath));
            $mimeType = mime_content_type($imagePath);

            $response = Http::timeout(60)->post($this->geminiApiUrl . '?key=' . $this->geminiApiKey, [
                'contents' => [
                    [
                        'parts' => [
                            [
                                'text' => $prompt
                            ],
                            [
                                'inline_data' => [
                                    'mime_type' => $mimeType,
                                    'data' => $imageData
                                ]
                            ]
                        ]
                    ]
                ],
                'generationConfig' => [
                    'temperature' => 0.3,
                    'topK' => 20,
                    'topP' => 0.8,
                    'maxOutputTokens' => 1024,
                ]
            ]);

            if ($response->successful()) {
                $data = $response->json();
                if (isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                    return $data['candidates'][0]['content']['parts'][0]['text'];
                }
            }

            Log::error('Gemini API Response Error: ' . $response->body());
            return 'عذراً، حدث خطأ في تحليل الصورة. يرجى المحاولة مرة أخرى.';

        } catch (\Exception $e) {
            Log::error('Error analyzing car image: ' . $e->getMessage());
            return 'حدث خطأ في تحليل الصورة، يرجى المحاولة مرة أخرى.';
        }
    }

    /**
     * بناء نص التحليل لحالة السيارة
     */
    private function buildCarAnalysisPrompt($carInfo)
    {
        $carDetails = [];
        
        if ($carInfo->car_brand) $carDetails[] = "العلامة التجارية: {$carInfo->car_brand}";
        if ($carInfo->car_model) $carDetails[] = "الموديل: {$carInfo->car_model}";
        if ($carInfo->car_year) $carDetails[] = "سنة الصنع: {$carInfo->car_year}";
        if ($carInfo->current_mileage) $carDetails[] = "المسافة المقطوعة: {$carInfo->current_mileage} كم";
        if ($carInfo->last_oil_change) $carDetails[] = "آخر تغيير زيت: {$carInfo->last_oil_change->format('Y-m-d')}";
        if ($carInfo->last_maintenance) $carDetails[] = "آخر صيانة: {$carInfo->last_maintenance->format('Y-m-d')}";
        if ($carInfo->fuel_level) $carDetails[] = "مستوى الوقود: {$carInfo->fuel_level}%";
        if ($carInfo->notes) $carDetails[] = "ملاحظات: {$carInfo->notes}";

        $carDetailsText = implode("\n", $carDetails);

        return "أنت خبير في صيانة السيارات. قم بتحليل حالة السيارة التالية وقدم نصائح للصيانة:

معلومات السيارة:
{$carDetailsText}

التاريخ الحالي: " . now()->format('Y-m-d') . "

يرجى تقديم:
1. تقييم عام لحالة السيارة
2. نصائح للصيانة الوقائية
3. التنبيهات والتحذيرات إن وجدت
4. توقيتات الصيانة القادمة المقترحة

اجعل الإجابة بالعربية وواضحة ومفيدة.";
    }

    /**
     * بناء نص التشخيص للمشاكل
     */
    private function buildDiagnosisPrompt($problemDescription, $carInfo)
    {
        $carDetails = [];
        
        if (!empty($carInfo['car_brand'])) $carDetails[] = "العلامة التجارية: {$carInfo['car_brand']}";
        if (!empty($carInfo['car_model'])) $carDetails[] = "الموديل: {$carInfo['car_model']}";
        if (!empty($carInfo['car_year'])) $carDetails[] = "سنة الصنع: {$carInfo['car_year']}";
        if (!empty($carInfo['current_mileage'])) $carDetails[] = "المسافة المقطوعة: {$carInfo['current_mileage']} كم";
        if (!empty($carInfo['last_oil_change'])) $carDetails[] = "آخر تغيير زيت: {$carInfo['last_oil_change']}";
        if (!empty($carInfo['last_maintenance'])) $carDetails[] = "آخر صيانة: {$carInfo['last_maintenance']}";
        if (!empty($carInfo['fuel_level'])) $carDetails[] = "مستوى الوقود: {$carInfo['fuel_level']}%";
        if (!empty($carInfo['notes'])) $carDetails[] = "ملاحظات: {$carInfo['notes']}";

        $carDetailsText = !empty($carDetails) ? implode("\n", $carDetails) : "لا توجد معلومات مسجلة عن السيارة";

        return "أنت خبير في تشخيص أعطال السيارات. قم بتشخيص المشكلة التالية:

وصف المشكلة:
{$problemDescription}

معلومات السيارة:
{$carDetailsText}

يرجى تقديم:
1. التشخيص المحتمل للمشكلة
2. الأسباب المحتملة
3. الحلول المقترحة
4. مدى خطورة المشكلة
5. هل يمكن قيادة السيارة أم لا
6. التكلفة التقريبية للإصلاح (إذا أمكن)

اجعل الإجابة بالعربية وواضحة ومفصلة.";
    }

    /**
     * بناء النص لتحليل الصورة السريع
     */
    private function buildQuickAnalysisPrompt()
    {
        return "أنت خبير في السيارات والتعرف على المركبات. قم بتحليل الصورة المرفوعة وأجب باللغة العربية فقط.

من خلال الصورة، قم بتقديم المعلومات التالية بدقة:

1. **نوع المركبة** (سيارة - شاحنة - دراجة نارية - إلخ)
2. **العلامة التجارية** (الماركة)
3. **الموديل** 
4. **سنة الصنع التقريبية**
5. **الحالة الظاهرية** من خلال الصورة:
   - الحالة الخارجية (جيدة - متوسطة - سيئة)
   - أي أضرار مرئية
   - التآكل الظاهر
6. **التقييم الميكانيكي الأولي** بناءً على المظهر الخارجي
7. **ملاحظات عامة** عن المركبة

إذا لم تتمكن من التعرف على عنصر معين، اذكر ذلك بوضوح.

اجعل إجابتك منظمة وواضحة، مع استخدام العناوين لكل قسم.";
    }
}