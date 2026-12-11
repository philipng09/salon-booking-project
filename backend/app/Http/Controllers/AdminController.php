<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Salon;
use App\Models\Booking;
use App\Models\Blog;
use App\Models\Review;
use App\Models\Payment;
use App\Models\HairModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    // 1. Dashboard quản trị hệ thống
    public function dashboard()
    {
        // NG33 - Refund financial summary.
        $financial = Payment::query()
            ->where('payments.status', 'paid')
            ->leftJoin('refunds', function ($join) {
                $join->on('refunds.payment_id', '=', 'payments.id')
                    ->where('refunds.status', '=', 'succeeded');
            })
            ->selectRaw(
                'COALESCE(SUM(payments.amount), 0) AS gross_amount'
            )
            ->selectRaw(
                'COALESCE(SUM(refunds.amount), 0) AS refunded_amount'
            )
            ->selectRaw(
                'COALESCE(SUM(payments.amount - COALESCE(refunds.amount, 0)), 0) AS net_amount'
            )
            ->first();

        return response()->json([
            'total_users' => User::count(),

            'total_customers' => User::where(
                'role',
                'customer'
            )->count(),

            'total_salon_owners' => User::where(
                'role',
                'salon_owner'
            )->count(),

            'total_salons' => Salon::count(),

            'total_bookings' => Booking::count(),

            'pending_bookings' => Booking::where(
                'status',
                'pending'
            )->count(),

            'completed_bookings' => Booking::where(
                'status',
                'completed'
            )->count(),

            'total_reviews' => Review::count(),

            'total_blogs' => Blog::count(),
'total_revenue' => (float) $financial->net_amount,
            'gross_received' => (float) $financial->gross_amount,
            'total_refunded' => (float) $financial->refunded_amount,
            'total_hair_models' => HairModel::count(),

            'users' => User::select(
                'id',
                'full_name',
                'email',
                'role',
                'status',
                'created_at'
            )->latest()->paginate(20)
        ]);
    }

    // 2. Khóa hoặc mở khóa tài khoản
    public function toggleUser(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            // Không cho phép tự khóa tài khoản quản trị.
            if ((int) $user->id === (int) $request->user()->id) {
                return response()->json([
                    'message' => 'Không thể tự khóa tài khoản.'
                ], 422);
            }

            if (!in_array($user->status, ['active', 'locked'], true)) {
                return response()->json([
                    'message' => 'Trạng thái tài khoản không hợp lệ.'
                ], 422);
            }

            $user->status = $user->status === 'active' ? 'locked' : 'active';
            $user->save();

            return response()->json([
                'message' => $user->status === 'locked'
                    ? 'Đã khóa tài khoản.'
                    : 'Đã mở khóa tài khoản.',
                'user' => $user
            ]);
        });
    }

    // 3. Cập nhật trạng thái salon
    public function updateSalonStatus(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|in:pending,active,locked'
        ]);

        return DB::transaction(function () use ($id, $data) {
            $salon = Salon::query()->lockForUpdate()->findOrFail($id);
            $salon->update(['status' => $data['status']]);

            return response()->json([
                'message' => 'Cập nhật trạng thái salon thành công.',
                'salon' => $salon
            ]);
        });
    }

    // 4. Kiểm duyệt tin tuyển mẫu tóc
    public function moderateHairModel(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|in:active,closed'
        ]);

        $hairModel = HairModel::findOrFail($id);

        $hairModel->update([
            'status' => $data['status']
        ]);

        return response()->json([
            'message' => 'Cập nhật trạng thái tin tuyển thành công.',
            'hair_model' => $hairModel
        ]);
    }

    // 5. Xóa bài viết
    public function destroyBlog($id)
    {
        $blog = Blog::findOrFail($id);

        $blog->delete();

        return response()->json([
            'message' => 'Xóa bài viết thành công.'
        ]);
    }

   // 6. Xóa đánh giá vi phạm & cập nhật điểm sao salon
public function destroyReview($id)
{
    return DB::transaction(function () use ($id) {
        $review = Review::findOrFail($id);
        $salonId = $review->salon_id;
        $review->delete();

        $salon = Salon::find($salonId);
        if ($salon) {
            $avgRating = Review::where('salon_id', $salonId)->avg('rating');
            $salon->rating = $avgRating ? round($avgRating, 1) : 0;
            $salon->save();
        }

        return response()->json([
            'message' => 'Xóa đánh giá thành công và đã cập nhật điểm salon.'
        ]);
    });
}
// 7. Danh sách người dùng (HN03)
public function users(Request $request)
{
    $users = User::select('id', 'full_name', 'email', 'phone', 'role', 'status', 'created_at')
        ->when($request->role, fn($q, $role) => $q->where('role', $role))
        ->when($request->status, fn($q, $status) => $q->where('status', $status))
        ->latest()
        ->paginate(20);

    return response()->json($users);
}

// 8. Danh sách Salon toàn hệ thống (HN05)
public function salons(Request $request)
{
    $salons = Salon::with(['owner:id,full_name,email', 'services'])
        ->when($request->status, fn($q, $status) => $q->where('status', $status))
        ->latest()
        ->paginate(20);

    return response()->json($salons);
}

// 9. Danh sách Booking toàn sàn có lọc (HN07)
public function bookings(Request $request)
{
    $bookings = Booking::with(['user:id,full_name,email', 'salon:id,name', 'stylist:id,name'])
        ->when($request->salon_id, fn($q, $salonId) => $q->where('salon_id', $salonId))
        ->when($request->status, fn($q, $status) => $q->where('status', $status))
        ->when($request->date, fn($q, $date) => $q->whereDate('booking_date', $date))
        ->latest()
        ->paginate(20);

    return response()->json($bookings);
}

// 10. Danh sách Payment toàn sàn (HN08)
public function payments(Request $request)
{
    $payments = Payment::with([
        'booking.user:id,full_name,email',
        'booking.salon:id,name',
        'refund:id,payment_id,amount,status,refunded_at'
    ])
        ->when($request->status, fn($q, $status) => $q->where('status', $status))
        ->when($request->method, fn($q, $method) => $q->where('method', $method))
        ->latest()
        ->paginate(20);

    return response()->json($payments);
}

// 11. Danh sách tin tuyển mẫu tóc (HN10)
public function hairModels(Request $request)
{
    $hairModels = HairModel::with(['salon:id,name'])
        ->when($request->status, fn($q, $status) => $q->where('status', $status))
        ->latest()
        ->paginate(20);

    return response()->json($hairModels);
}

// 12. Danh sách bài Blog (HN12)
public function blogs()
{
    $blogs = Blog::with(['author:id,full_name'])
        ->latest()
        ->paginate(20);

    return response()->json($blogs);
}

// 13. Danh sách đánh giá Review (HN13)
public function reviews()
{
    $reviews = Review::with(['user:id,full_name', 'salon:id,name'])
        ->latest()
        ->paginate(20);

    return response()->json($reviews);
}
}