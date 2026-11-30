@if($order->cheque_review_status)
    <section class="admin-card space-y-4 p-6">
        <h2 class="font-bold">درخواست خرید با چک</h2>
        <p>{{ match ($order->cheque_review_status) {
            'submitted' => 'در انتظار بررسی',
            'approved' => 'تأیید شده',
            'rejected' => 'رد شده',
        } }}</p>
        @foreach($order->installments->where('type', 'cheque') as $cheque)
            <div class="space-y-1">
                <p>{{ $cheque->cheque_number }} · {{ $cheque->cheque_bank }} · {{ $cheque->cheque_holder }}</p>
                <p>{{ $cheque->formatted_amount }} · {{ $cheque->due_date ? \App\Helpers\JalaliHelper::format($cheque->due_date, 'Y/m/d') : '—' }}</p>
                @if($cheque->cheque_image_path)
                    <a class="underline" href="{{ route('admin.orders.cheques.download', [$order, $cheque]) }}">دریافت تصویر چک</a>
                @endif
            </div>
        @endforeach
        @foreach($errors->get('decision') as $error)
            <p class="text-red-700">{{ $error }}</p>
        @endforeach
        @foreach($errors->get('cheques') as $error)
            <p class="text-red-700">{{ $error }}</p>
        @endforeach
        @if($order->cheque_review_status === 'submitted' && $order->status === 'pending')
            <form method="POST" action="{{ route('admin.orders.cheques.decide', $order) }}" class="flex gap-3">
                @csrf
                @method('PATCH')
                <input type="hidden" name="revision" value="{{ $order->chequeReviewRevision() }}">
                <button class="admin-btn" name="decision" value="approved">تأیید چک‌ها</button>
                <button class="admin-btn" name="decision" value="rejected">رد درخواست</button>
            </form>
        @endif
    </section>
@endif
