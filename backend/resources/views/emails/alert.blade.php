<x-emails.layout :locale="$lang" :title="$title">

  <h1 style="margin:0 0 18px;font-size:22px;font-weight:700;color:#1f1b16;line-height:1.35;text-align:{{ $lang === 'ar' ? 'right' : 'left' }};">
    {{ $title }}
  </h1>

  @foreach ($details as $detail)
    <p style="margin:0 0 8px;font-size:15px;color:#5c4f3a;line-height:1.65;text-align:{{ $lang === 'ar' ? 'right' : 'left' }};">
      <bdi>{{ $detail }}</bdi>
    </p>
  @endforeach

  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:24px;">
    <tr>
      <td align="{{ $lang === 'ar' ? 'right' : 'left' }}">
        <a href="{{ $url }}"
           style="display:inline-block;background:#c9a227;color:#1f1b16;text-decoration:none;font-size:14px;font-weight:700;padding:13px 28px;border-radius:8px;">
          {{ $button }}
        </a>
      </td>
    </tr>
  </table>

</x-emails.layout>
