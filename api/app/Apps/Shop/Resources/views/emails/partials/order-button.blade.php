{{--
    @file order-button.blade.php
    @path app/Apps/Shop/Resources/views/emails/partials/order-button.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Button to the page of the order for its buyer: $orderUrl (ShopOrder::publicUrl()), text $l['order_page_link'].
--}}
<p style="margin:0 0 24px;"><a href="{{ $orderUrl }}" style="display:inline-block;padding:10px 20px;border-radius:999px;background:#18181b;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">{{ $l['order_page_link'] }}</a></p>
