<?php

namespace App\Domain\Orders\Services;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Events\OrderCreated;
use App\Domain\Orders\Exceptions\InsufficientInventoryException;
use App\Domain\Orders\Exceptions\PaymentFailedException;
use App\Domain\Products\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Design the complete order placement workflow
 * 
 *  to address following concerns:
 * - Inventory locking (prevent race conditions)
 * - Proper rollback on payment failure
 * - Separation of concerns (inventory update extracted)
 * - Better error context
 */
class OrderService
{
    public function placeOrder(array $orderData): Order
    {
        return DB::transaction(function () use ($orderData) {

            // Step 1: Validate and LOCK inventory (prevent race conditions)
            $this->validateAndReserveInventory($orderData['items']);

            // Step 2: Create the order record
            $order = $this->createOrder($orderData);

            // Step 3: Apply discounts if applicable
            if (isset($orderData['coupon_code'])) {
                $this->applyDiscount($order, $orderData['coupon_code']);
            }

            // Step 4: Calculate tax
            $this->calculateTax($order);

            try {
                // Step 5: Process payment
                $this->processPayment($order);

                // Step 6: Commit inventory reduction (in case of payment succeeded)
                $this->updateInventory($order);

                // Step 7: Update order status
                $order->update(['status' => OrderStatus::CONFIRMED]);
            } catch (PaymentFailedException $e) {
                // Payment failed - order stays in PENDING, inventory not reduced
                $order->update(['status' => OrderStatus::PAYMENT_FAILED]);

                // In production, consider notifying user/admin here (may be i can integrate notification system (email, slack etc))
                Log::warning('Payment failed for order', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);

                // Throw to trigger transaction rollback
                throw $e;
            }

            // Step 8: Dispatch event for async tasks (emails, analytics)
            event(new OrderCreated($order));

            // In production, consider notifying user/admin here (may be i can integrate notification system (email, slack etc))
            Log::info('Order placed successfully', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'total' => $order->total,
            ]);

            // Return fresh order with relations
            return $order->fresh('items.product');
        });
    }


    /**
     * Single purpose action (may i can create in Actions folder), 
     * Create order and associated items
     */
    private function createOrder(array $data): Order
    {
        $order = Order::create([
            'order_number' => $this->generateOrderNumber(),
            'client_id' => $data['client_id'],
            'user_id' => $data['user_id'],
            'status' => OrderStatus::PENDING,
            'subtotal' => $this->calculateSubtotal($data['items']),
            'total' => $this->calculateSubtotal($data['items']), // Will be updated
            'shipping_address' => $data['shipping_address'] ?? null,
        ]);

        // Create order items (in bulk for efficiency by skipping foreach loop - single query vs N queries)
        $orderItems = array_map(function ($item) use ($order) {
            return [
                'order_id' => $order->id,
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['price'],
                'subtotal' => $item['price'] * $item['quantity'],
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }, $data['items']);

        DB::table('order_items')->insert($orderItems);

        return $order->load('items.product');
    }

    /**
     * I will use row locking to prevent race conditions
     * 
     * Without locking:- Two simultaneous orders could both read stock=5,
     * both think they can order 3, resulting in -1 stock
     */
    private function validateAndReserveInventory(array $items): void
    {
        foreach ($items as $item) {
            // lockForUpdate() prevents other transactions from reading this row
            $product = Product::where('id', $item['product_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($product->stock < $item['quantity']) {
                throw new InsufficientInventoryException(
                    "Insufficient stock for product: {$product->name}. Available: {$product->stock}, Requested: {$item['quantity']}"
                );
            }
        }
    }

    /**
     * Extract inventory update to separate method
     * Only called after payment succeeds
     */
    private function updateInventory(Order $order): void
    {
        foreach ($order->items as $item) {
            $item->product->decrement('stock', $item->quantity);
        }
    }

    private function applyDiscount(Order $order, string $couponCode): void
    {
        // Validate coupon (existence, expiration, usage limits)
        $discountAmount = $order->subtotal * 0.10; // Example: 10% off

        $order->update([
            'discount_amount' => $discountAmount,
            'total' => $order->total - $discountAmount,
        ]);
    }

    private function calculateTax(Order $order): void
    {
        // Use real tax service based on address
        $taxRate = 0.08;
        $taxAmount = $order->total * $taxRate;

        $order->update([
            'tax_amount' => $taxAmount,
            'total' => $order->total + $taxAmount,
        ]);
    }

    /**
     * Proper exception handling with context
     */
    private function processPayment(Order $order): void
    {
        // Integrate real payment gateway (Stripe, PayPal)
        // This should be idempotent (safe to retry)

        // Simulated payment processing
        $paymentSuccessful = true; 

        if (!$paymentSuccessful) {
            throw new PaymentFailedException(
                "Payment gateway declined transaction for order {$order->order_number}"
            );
        }

        $order->update([
            'payment_id' => 'txn_' . uniqid(),
            'payment_status' => 'completed',
            'paid_at' => now(),
        ]);
    }

    private function calculateSubtotal(array $items): float
    {
        return array_reduce(
            $items,
            fn($total, $item) => $total + ($item['price'] * $item['quantity']),
            0.0
        );
    }

    private function generateOrderNumber(): string
    {
        return 'ORD-' . now()->format('Ymd') . '-' . str_pad(mt_rand(1, 99999), 5, '0', STR_PAD_LEFT);
    }
}


// OrderController.php

namespace App\Http\Controllers\Api;

use App\Domain\Orders\Services\OrderService;
use App\Domain\Orders\Exceptions\InsufficientInventoryException;
use App\Domain\Orders\Exceptions\PaymentFailedException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    public function __construct(
        private OrderService $orderService
    ) {}

    /**
     * Create a new order
     * 
     * - Use ApiResponse for consistent structure
     * - Specific exception handling with proper HTTP codes
     * - Validation errors handled separately
     */
    public function store(Request $request): JsonResponse
    {
        try {
            // In production i will extract to CreateOrderRequest
            $validated = $request->validate([
                'client_id' => 'required|exists:clients,id',
                'user_id' => 'required|exists:users,id',
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:products,id',
                'items.*.quantity' => 'required|integer|min:1',
                'items.*.price' => 'required|numeric|min:0',
                'coupon_code' => 'nullable|string|max:50',
                'shipping_address' => 'nullable|array',
            ]);

            $order = $this->orderService->placeOrder($validated);

            return ApiResponse::created([
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'total' => $order->total,
            ], 'Order placed successfully');
        } catch (ValidationException $e) {
            // Laravel automatically throws this, but i will handle it explicitly
            return ApiResponse::validationError(
                $e->errors(),
                'Please check your input'
            );
        } catch (InsufficientInventoryException $e) {
            return ApiResponse::error(
                'Cannot process order due to insufficient inventory',
                422,
                ['details' => $e->getMessage()]
            );
        } catch (PaymentFailedException $e) {
            return ApiResponse::error(
                'Payment processing failed',
                402, // Payment Required
                ['details' => 'Your payment could not be processed. Please try again or use a different payment method.']
            );
        } catch (\Exception $e) {
            Log::error('Order creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'user_id' => $request->input('user_id'),
            ]);

            return ApiResponse::serverError(
                'Failed to process order. Please try again later.',
                config('app.debug') ? ['error' => $e->getMessage()] : null
            );
        }
    }

    /**
     * List orders with pagination
     */
    public function index(Request $request): JsonResponse
    {
        $orders = Order::where('client_id', $request->user()->client_id)
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->with(['items.product', 'user'])
            ->latest()
            ->paginate(20);

        return ApiResponse::paginated($orders, 'Orders retrieved successfully');
    }
}


// ApiResponse for unified API Response

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ApiResponse
{
    public static function success(
        mixed $data = null,
        string $message = 'Success',
        int $statusCode = Response::HTTP_OK,
        array $meta = []
    ): JsonResponse {
        $response = [
            'success' => true,
            'message' => $message,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        if (!empty($meta)) {
            $response['meta'] = $meta;
        }

        return response()->json($response, $statusCode);
    }

    public static function error(
        string $message = 'An error occurred',
        int $statusCode = Response::HTTP_BAD_REQUEST,
        ?array $errors = null,
        mixed $data = null
    ): JsonResponse {
        $response = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null) {
            $response['errors'] = $errors;
        }

        if ($data !== null) {
            $response['data'] = $data;
        }

        return response()->json($response, $statusCode);
    }

    public static function paginated($paginator, string $message = 'Success'): JsonResponse
    {
        return self::success(
            data: $paginator->items(),
            message: $message,
            meta: [
                'pagination' => [
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ]
        );
    }

    public static function created(mixed $data = null, string $message = 'Resource created successfully'): JsonResponse
    {
        return self::success($data, $message, Response::HTTP_CREATED);
    }

    public static function validationError(array $errors, string $message = 'Validation failed'): JsonResponse
    {
        return self::error($message, Response::HTTP_UNPROCESSABLE_ENTITY, $errors);
    }

    public static function notFound(string $message = 'Resource not found'): JsonResponse
    {
        return self::error($message, Response::HTTP_NOT_FOUND);
    }

    public static function unauthorized(string $message = 'Unauthorized'): JsonResponse
    {
        return self::error($message, Response::HTTP_UNAUTHORIZED);
    }

    public static function forbidden(string $message = 'Forbidden'): JsonResponse
    {
        return self::error($message, Response::HTTP_FORBIDDEN);
    }

    public static function serverError(string $message = 'Internal server error', mixed $data = null): JsonResponse
    {
        return self::error($message, Response::HTTP_INTERNAL_SERVER_ERROR, null, $data);
    }
}
