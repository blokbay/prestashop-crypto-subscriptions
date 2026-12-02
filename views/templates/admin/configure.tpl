{**
 * Blokbay Crypto Subscriptions for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="blokbaysubs-products">
  <h3>{$bbs.t.products|escape:'html':'UTF-8'}</h3>
  <form method="post" action="{$bbs.url|escape:'html':'UTF-8'}" class="form-inline">
    <label>{$bbs.t.product_id|escape:'html':'UTF-8'} <input type="number" min="1" name="id_product" class="form-control fixed-width-sm" required></label>
    <label>{$bbs.t.period|escape:'html':'UTF-8'}
      <select name="period" class="form-control fixed-width-lg">
        {foreach from=$bbs.periods key=k item=v}<option value="{$k|escape:'html':'UTF-8'}"{if $k == 'month'} selected{/if}>{$v|escape:'html':'UTF-8'}</option>{/foreach}
      </select>
    </label>
    <label>{$bbs.t.length|escape:'html':'UTF-8'} <input type="number" min="0" name="length" class="form-control fixed-width-sm"></label>
    <button type="submit" name="submitBlokbaysubsProduct" value="1" class="btn btn-primary">{$bbs.t.add|escape:'html':'UTF-8'}</button>
    <p class="help-block">{$bbs.t.length_help|escape:'html':'UTF-8'}</p>
  </form>
  {if $bbs.products}
    <table class="table">
      <thead><tr><th>{$bbs.t.product_id|escape:'html':'UTF-8'}</th><th>{$bbs.t.product|escape:'html':'UTF-8'}</th><th>{$bbs.t.period|escape:'html':'UTF-8'}</th><th>{$bbs.t.length|escape:'html':'UTF-8'}</th><th></th></tr></thead>
      <tbody>
        {foreach from=$bbs.products item=p}
          <tr>
            <td>{$p.id_product|intval}</td><td>{$p.name|escape:'html':'UTF-8'}</td><td>{$p.period|escape:'html':'UTF-8'}</td><td>{$p.length|escape:'html':'UTF-8'}</td>
            <td><form method="post" action="{$bbs.url|escape:'html':'UTF-8'}"><input type="hidden" name="id_product" value="{$p.id_product|intval}"><button type="submit" name="deleteBlokbaysubsProduct" value="1" class="btn btn-default btn-xs">{$bbs.t.remove|escape:'html':'UTF-8'}</button></form></td>
          </tr>
        {/foreach}
      </tbody>
    </table>
  {/if}
</div>

<div class="panel" id="blokbaysubs-list">
  <h3>{$bbs.t.list|escape:'html':'UTF-8'}</h3>
  {if !$bbs.subs}
    <p>{$bbs.t.none|escape:'html':'UTF-8'}</p>
  {else}
    <table class="table">
      <thead><tr><th>#</th><th>{$bbs.t.customer|escape:'html':'UTF-8'}</th><th>{$bbs.t.subscription|escape:'html':'UTF-8'}</th><th>{$bbs.t.amount|escape:'html':'UTF-8'}</th><th>{$bbs.t.status|escape:'html':'UTF-8'}</th><th>{$bbs.t.next|escape:'html':'UTF-8'}</th><th>{$bbs.t.renewal|escape:'html':'UTF-8'}</th><th>{$bbs.t.actions|escape:'html':'UTF-8'}</th></tr></thead>
      <tbody>
        {foreach from=$bbs.subs item=s}
          <tr>
            <td>{$s.id|intval}</td>
            <td>{$s.email|escape:'html':'UTF-8'}</td>
            <td>{$s.name|escape:'html':'UTF-8'}<br><small>{$s.payments|escape:'html':'UTF-8'}</small></td>
            <td>{$s.amount|escape:'html':'UTF-8'}</td>
            <td>{$s.status|escape:'html':'UTF-8'}</td>
            <td>{$s.next|escape:'html':'UTF-8'}</td>
            <td>{if $s.renewal}#{$s.renewal|intval}{/if}</td>
            <td>
              <form method="post" action="{$bbs.url|escape:'html':'UTF-8'}" style="display:inline">
                <input type="hidden" name="id_subscription" value="{$s.id|intval}">
                {if $s.can_send}<button type="submit" name="blokbaysubsSendLink" value="1" class="btn btn-default btn-xs">{$bbs.t.send|escape:'html':'UTF-8'}</button>{/if}
                {if $s.can_cancel}<button type="submit" name="blokbaysubsCancel" value="1" class="btn btn-default btn-xs" onclick="return confirm('{$bbs.t.cancel_q|escape:'javascript':'UTF-8'}');">{$bbs.t.cancel|escape:'html':'UTF-8'}</button>{/if}
              </form>
            </td>
          </tr>
        {/foreach}
      </tbody>
    </table>
  {/if}
</div>

<div class="panel" id="blokbaysubs-cron">
  <h3>{$bbs.t.cron|escape:'html':'UTF-8'}</h3>
  <p>{$bbs.t.cron_help|escape:'html':'UTF-8'}</p>
  <p><code>{$bbs.cron|escape:'html':'UTF-8'}</code></p>
</div>
