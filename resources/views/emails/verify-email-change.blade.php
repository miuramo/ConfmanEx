<x-mail::message>
# メールアドレスを変更しようとしています

このメールアドレスを設定するには、下のボタンを押して確認してください。

<x-mail::button :url="$verificationUrl">
メールアドレスを確認する
</x-mail::button>

このリンクは60分間有効です。

---

[{{ config('app.name') }}]({{ env('APP_URL') }})

</x-mail::message>

