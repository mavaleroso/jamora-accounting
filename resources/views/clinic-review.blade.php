<!doctype html><html lang="en"><meta charset="utf-8"><title>Conversion review</title>
<body style="max-width:720px;margin:6% auto;font:18px system-ui">
<a href="/clinic-transfers">← Transfers</a><h1>Review {{$review['slip']}}</h1>
<p>{{$review['clinic']}} · Customer payable stays ₱{{number_format($review['payable'],2)}}</p>
@foreach($review['prices'] as $line=>$price)<p>Order line {{$line}} · ₱{{number_format($price/100,2)}}</p>@endforeach
<h2>Original retail value ₱{{number_format(array_sum($review['prices'])/100,2)}}</h2>
@if($hold?->status==='converted')Already converted.
@else<form method="post">@csrf<input type="hidden" name="order_id" value="{{$id}}"><button>{{$hold?'Retry held conversion':'Approve conversion and retain pricing'}}</button></form>@endif
</body></html>
