<?php

namespace App\Http\Controllers;

use App\Models\CartItem;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Stylist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Giỏ dịch vụ lưu trong database theo tài khoản khách hàng.
 * Mục đích: cùng một tài khoản, mở trình duyệt / máy khác vẫn thấy cùng một giỏ.
 *
 *   GET /cart-items  -> lấy giỏ của người đang đăng nhập
 *   PUT /cart-items  -> ghi đè toàn bộ giỏ bằng danh sách gửi lên (js/cart.js gọi sau mỗi lần sửa giỏ)
 */
class CartController extends Controller
{
    private const MAX_ITEMS = 50;

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'items' => $this->itemsOf($request->user()->id),
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:'.self::MAX_ITEMS],
            'items.*.salonId' => ['required', 'integer', 'min:1'],
            'items.*.serviceId' => ['required', 'integer', 'min:1'],
            'items.*.stylistId' => ['nullable', 'integer', 'min:1'],
            'items.*.date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.time' => ['nullable', 'date_format:H:i'],
        ]);

        $userId = $request->user()->id;
        $rows = $this->validRows($data['items'], $userId);

        DB::transaction(function () use ($userId, $rows) {
            CartItem::where('user_id', $userId)->delete();

            foreach ($rows as $row) {
                CartItem::create($row);
            }
        });

        return response()->json([
            'items' => $this->itemsOf($userId),
        ]);
    }

    /**
     * Chỉ giữ dịch vụ còn bán, thuộc đúng salon đang hoạt động.
     * Lịch dự kiến sai (chuyên viên không thuộc salon, thiếu ngày/giờ) thì bỏ lịch, vẫn giữ dịch vụ.
     */
    private function validRows(array $items, int $userId): array
    {
        $serviceIds = collect($items)->pluck('serviceId')->map(fn ($id) => (int) $id)->unique();
        $stylistIds = collect($items)->pluck('stylistId')->filter()->map(fn ($id) => (int) $id)->unique();

        // Service có global scope "active" -> dịch vụ ngừng cung cấp tự bị loại
        $services = Service::whereIn('id', $serviceIds)->get()->keyBy('id');
        $activeSalonIds = Salon::whereIn('id', $services->pluck('salon_id'))
            ->where('status', 'active')
            ->pluck('id')
            ->all();
        $stylists = Stylist::whereIn('id', $stylistIds)->get()->keyBy('id');

        $rows = [];

        foreach ($items as $item) {
            $serviceId = (int) $item['serviceId'];
            $salonId = (int) $item['salonId'];
            $service = $services->get($serviceId);

            if (!$service || (int) $service->salon_id !== $salonId
                || !in_array($salonId, $activeSalonIds, true)
                || isset($rows[$serviceId])) {
                continue;
            }

            $row = [
                'user_id' => $userId,
                'salon_id' => $salonId,
                'service_id' => $serviceId,
                'stylist_id' => null,
                'booking_date' => null,
                'start_time' => null,
            ];

            $stylist = !empty($item['stylistId']) ? $stylists->get((int) $item['stylistId']) : null;

            if ($stylist && (int) $stylist->salon_id === $salonId
                && !empty($item['date']) && !empty($item['time'])) {
                $row['stylist_id'] = $stylist->id;
                $row['booking_date'] = $item['date'];
                $row['start_time'] = $item['time'];
            }

            $rows[$serviceId] = $row;
        }

        return array_values($rows);
    }

    private function itemsOf(int $userId): array
    {
        return CartItem::where('user_id', $userId)
            ->orderBy('id')
            ->get()
            ->map(fn (CartItem $item) => $item->toCartArray())
            ->all();
    }
}
