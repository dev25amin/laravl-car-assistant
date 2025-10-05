<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeCarConditionJob;
use App\Jobs\DiagnoseProblemJob;
use App\Jobs\QuickImageAnalysisJob;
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

class CarAssistantController extends Controller
{
    private GeminiService $geminiService;
    private $geminiApiKey = 'AIzaSyBBr5Yc4VD7Rakv0_FHSug4r0YyVAcCx5A';
    private $geminiApiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent';

    public function __construct(GeminiService $geminiService)
    {
        $this->geminiService = $geminiService;
        $this->middleware('auth');
    }

    /**
     * عرض الصفحة الرئيسية للمساعد الذكي
     */
    public function index()
    {
        $userId = Auth::id();
        
        $carInfo = CarInfo::where('user_id', $userId)->latest()->first();
        
        $analysisCount = CarAnalysis::where('user_id', $userId)->count();
        $conditionAnalysisCount = CarAnalysis::where('user_id', $userId)
            ->where('analysis_type', 'condition_analysis')->count();
        $problemDiagnosisCount = CarAnalysis::where('user_id', $userId)
            ->where('analysis_type', 'problem_diagnosis')->count();
        
        $analyses = CarAnalysis::where('user_id', $userId)
            ->with('carInfo')
            ->orderBy('created_at', 'desc')
            ->paginate(10);
            
        return view('car_assistant', compact('analyses','carInfo', 'analysisCount', 'conditionAnalysisCount', 'problemDiagnosisCount'));
    }

    /**
     * حفظ أو تحديث معلومات السيارة مع Queue
     */
    public function saveCarInfo(Request $request)
    {
        $userId = Auth::id();
        
        $requestId = md5(serialize($request->all()) . time());
        $cacheKey = 'car_analysis_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300);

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
                $existingCarInfo = CarInfo::where('user_id', $userId)->first();
                
                if ($existingCarInfo) {
                    $existingCarInfo->update($validatedData);
                    $carInfo = $existingCarInfo;
                } else {
                    $carInfo = CarInfo::create(array_merge($validatedData, ['user_id' => $userId]));
                }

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
                        'status' => 'completed'
                    ];
                }

                $analysisRecord = CarAnalysis::create([
                    'user_id' => $userId,
                    'car_info_id' => $carInfo->id,
                    'analysis_type' => 'condition_analysis',
                    'input_data' => json_encode($validatedData, JSON_UNESCAPED_UNICODE),
                    'analysis_result' => 'جاري التحليل...',
                    'analysis_date' => now(),
                    'status' => 'pending'
                ]);

                AnalyzeCarConditionJob::dispatch(
                    $analysisRecord->id,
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
                'car_info' => $result['carInfo'],
                'analysis' => $result['analysis'],
                'is_new_analysis' => $result['isNew'],
                'status' => $result['status'],
                'analysis_id' => $result['analysisId'] ?? null
            ]);

        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('خطأ في حفظ معلومات السيارة: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في حفظ المعلومات'
            ], 500);
        }
    }

    /**
     * تشخيص الأعطال الميكانيكية مع دعم الصور وQueue
     */
    public function diagnoseProblem(Request $request)
    {
        $userId = Auth::id();
        
        $requestId = md5($request->input('problem_description', '') . time());
        $cacheKey = 'problem_diagnosis_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300);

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

                DiagnoseProblemJob::dispatch(
                    $analysisRecord->id,
                    $problemDescription,
                    $carInfoArray,
                    $imagePaths
                )->onQueue('car_diagnosis');

                Cache::forget($cacheKey);
                
                return [
                    'diagnosis' => 'تم إرسال طلب التشخيص، ستحصل على النتائج قريباً',
                    'uploaded_images' => count($imagePaths),
                    'analysisId' => $analysisRecord->id,
                    'status' => 'pending'
                ];
            }, 3);

            return response()->json([
                'success' => true,
                'diagnosis' => $result['diagnosis'],
                'uploaded_images' => $result['uploaded_images'],
                'status' => $result['status'],
                'analysis_id' => $result['analysisId']
            ]);

        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('خطأ في تشخيص العطل: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في تشخيص العطل'
            ], 500);
        }
    }

    /**
     * تحليل الصورة السريع باستخدام Gemini Vision API مع Queue
     */
    public function quickImageAnalysis(Request $request)
    {
        $userId = Auth::id();
        
        $requestId = md5(time() . $userId);
        $cacheKey = 'quick_analysis_' . $userId . '_' . $requestId;
        
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب قيد المعالجة، يرجى الانتظار'
            ], 429);
        }
        
        Cache::put($cacheKey, true, 300);

        try {
            $validatedData = $request->validate([
                'quick_image' => 'required|image|mimes:jpeg,jpg,png,gif|max:5120',
            ]);

            $result = DB::transaction(function () use ($validatedData, $cacheKey, $userId) {
                $imagePath = $validatedData['quick_image']->store('quick_analysis', 'public');

                $carInfo = CarInfo::where('user_id', $userId)->first();
                $carInfoId = $carInfo ? $carInfo->id : null;

                $inputData = [
                    'analysis_type' => 'quick_image_analysis',
                    'image_path' => $imagePath,
                    'timestamp' => now()->format('Y-m-d H:i:s')
                ];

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

                QuickImageAnalysisJob::dispatch(
                    $analysisRecord->id,
                    $imagePath
                )->onQueue('quick_analysis');

                Cache::forget($cacheKey);

                return [
                    'analysis' => 'تم إرسال طلب التحليل، ستحصل على النتائج قريباً',
                    'image_path' => $imagePath,
                    'analysisId' => $analysisRecord->id,
                    'status' => 'pending'
                ];
            }, 3);

            return response()->json([
                'success' => true,
                'analysis' => $result['analysis'],
                'image_path' => $result['image_path'],
                'analysis_id' => $result['analysisId'],
                'status' => $result['status']
            ]);

        } catch (\Exception $e) {
            Cache::forget($cacheKey);
            Log::error('خطأ في التحليل السريع للصورة: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في تحليل الصورة'
            ], 500);
        }
    }

    /**
     * التحقق من حالة التحليل
     */
    public function checkAnalysisStatus($id)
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
                'status' => $analysis->status,
                'result' => $analysis->analysis_result,
                'created_at' => $analysis->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $analysis->updated_at->format('Y-m-d H:i:s')
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في التحقق من الحالة'
            ], 500);
        }
    }

    /**
     * الحصول على آخر التحليلات مع الحالة
     */
    public function getLatestAnalyses()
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
                        'status' => $analysis->status,
                        'result' => $analysis->status === 'completed' ? 
                                   Str::limit($analysis->analysis_result, 100) : 
                                   $analysis->analysis_result,
                        'created_at' => $analysis->created_at->diffForHumans()
                    ];
                });

            return response()->json([
                'success' => true,
                'analyses' => $analyses
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في جلب التحليلات'
            ], 500);
        }
    }

    /**
     * إعادة تشغيل تحليل فاشل
     */
    public function retryAnalysis($id)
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

            $analysis->update([
                'status' => 'pending',
                'analysis_result' => 'جاري إعادة المعالجة...'
            ]);

            $inputData = json_decode($analysis->input_data, true);

            if ($analysis->analysis_type === 'condition_analysis') {
                AnalyzeCarConditionJob::dispatch(
                    $analysis->id,
                    $inputData
                )->onQueue('car_analysis');
            } elseif ($analysis->analysis_type === 'problem_diagnosis') {
                $imagePaths = $analysis->analysis_images ? 
                             json_decode($analysis->analysis_images, true) : [];
                             
                DiagnoseProblemJob::dispatch(
                    $analysis->id,
                    $inputData['problem_description'],
                    $inputData['car_info'] ?? [],
                    $imagePaths
                )->onQueue('car_diagnosis');
            } elseif ($analysis->analysis_type === 'quick_image_analysis') {
                $images = $analysis->analysis_images ? 
                         json_decode($analysis->analysis_images, true) : [];
                         
                if (!empty($images)) {
                    QuickImageAnalysisJob::dispatch(
                        $analysis->id,
                        $images[0]
                    )->onQueue('quick_analysis');
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'تم إعادة إرسال التحليل للمعالجة'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ في إعادة التشغيل'
            ], 500);
        }
    }

    /**
     * اختبار الاتصال مع خدمة Gemini
     */
    public function testGemini()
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
                                 $data['candidates'][0]['content']['parts'][0]['text'] : 'لا يوجد رد'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'فشل في الاتصال مع خدمة Gemini',
                    'error' => $response->body()
                ]);
            }

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في اختبار الاتصال: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * عرض صفحة سجل التحليلات
     */
    public function analysisHistory()
    {
        $userId = Auth::id();
        
        $analyses = CarAnalysis::where('user_id', $userId)
            ->with('carInfo')
            ->orderBy('created_at', 'desc')
            ->paginate(10);
            
        return view('analysis_history', compact('analyses'));
    }

    /**
     * عرض تفاصيل تحليل معين
     */
    public function showAnalysis($id)
    {
        $userId = Auth::id();
        
        $analysis = CarAnalysis::where('user_id', $userId)
            ->with('carInfo')
            ->findOrFail($id);
            
        return view('analysis_details', compact('analysis'));
    }

    /**
     * حذف تحليل
     */
    public function deleteAnalysis($id)
    {
        try {
            $userId = Auth::id();
            
            $analysis = CarAnalysis::where('user_id', $userId)->findOrFail($id);
            $analysis->delete();
            
            return response()->json([
                'success' => true,
                'message' => 'تم حذف التحليل بنجاح'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ أثناء حذف التحليل'
            ]);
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
}