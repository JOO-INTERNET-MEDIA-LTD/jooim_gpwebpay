{if isset($gpwebpay_payment_status) && $gpwebpay_payment_status}
  <section class="gpwebpay-return alert {$gpwebpay_payment_status.alert_class|escape:'html':'UTF-8'}" role="status">
    <p class="gpwebpay-return__status">
      <strong>{l s='Payment status:' mod='jooim_gpwebpay'}</strong>
      {$gpwebpay_payment_status.label|escape:'html':'UTF-8'}
    </p>
    <p class="gpwebpay-return__message">{$gpwebpay_payment_status.message|escape:'html':'UTF-8'}</p>
    {if !empty($gpwebpay_repeat_url)}
      <a class="btn btn-primary" href="{$gpwebpay_repeat_url|escape:'html':'UTF-8'}" rel="noreferrer">{l s='Repeat payment' mod='jooim_gpwebpay'}</a>
    {/if}
  </section>
{/if}
