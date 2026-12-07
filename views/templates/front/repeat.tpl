{extends file='page.tpl'}
{block name='page_content'}
<div class="box gpwebpay-repeat">
  <h2>{l s='Repeat payment' mod='jooim_gpwebpay'}</h2>
  {if isset($repeat_url)}
    <p>{l s='The previous payment was not completed. You can try to pay again.' mod='jooim_gpwebpay'}</p>
    <form action="{$repeat_url|escape:'html':'UTF-8'}" method="post">
      <input type="hidden" name="gpwebpay_attempt" value="{$repeat_attempt|escape:'html':'UTF-8'}">
      <button type="submit" class="btn btn-primary">{l s='Continue to payment' mod='jooim_gpwebpay'}</button>
    </form>
  {else}
    <p class="alert alert-warning">{l s='The current payment status could not be displayed. Please check the order detail or contact us.' mod='jooim_gpwebpay'}</p>
  {/if}
</div>
{/block}
