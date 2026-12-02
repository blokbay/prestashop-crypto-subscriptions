{**
 * Blokbay Crypto Subscriptions for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
{extends file='customer/page.tpl'}

{block name='page_title'}{$bbs.t.title|escape:'html':'UTF-8'}{/block}

{block name='page_content'}
  {if !$bbs.rows}
    <p class="alert alert-info">{$bbs.t.none|escape:'html':'UTF-8'}</p>
  {else}
    <table class="table table-striped table-bordered">
      <thead class="thead-default">
        <tr>
          <th>{$bbs.t.subscription|escape:'html':'UTF-8'}</th>
          <th>{$bbs.t.status|escape:'html':'UTF-8'}</th>
          <th>{$bbs.t.amount|escape:'html':'UTF-8'}</th>
          <th>{$bbs.t.next|escape:'html':'UTF-8'}</th>
          <th>{$bbs.t.actions|escape:'html':'UTF-8'}</th>
        </tr>
      </thead>
      <tbody>
        {foreach from=$bbs.rows item=row}
          <tr class="blokbaysubs-row" data-id="{$row.id|intval}" data-status="{$row.status_code|escape:'html':'UTF-8'}">
            <td>#{$row.id|intval} {$row.name|escape:'html':'UTF-8'}{if $row.payments}<br><small>{$row.payments|escape:'html':'UTF-8'}</small>{/if}</td>
            <td>{$row.status|escape:'html':'UTF-8'}</td>
            <td>{$row.amount|escape:'html':'UTF-8'}</td>
            <td>{$row.next|escape:'html':'UTF-8'}</td>
            <td>
              {if $row.pay_url}<a class="btn btn-primary btn-sm blokbaysubs-pay" href="{$row.pay_url|escape:'html':'UTF-8'}">{$bbs.t.pay|escape:'html':'UTF-8'}</a>{/if}
              {if $row.can_cancel}
                <form method="post" action="{$bbs.action|escape:'html':'UTF-8'}" style="display:inline" onsubmit="return confirm('{$bbs.t.cancel_q|escape:'javascript':'UTF-8'}');">
                  <input type="hidden" name="token" value="{$bbs.token|escape:'html':'UTF-8'}">
                  <input type="hidden" name="id_subscription" value="{$row.id|intval}">
                  <button type="submit" name="blokbaysubs_cancel" value="1" class="btn btn-secondary btn-sm">{$bbs.t.cancel|escape:'html':'UTF-8'}</button>
                </form>
              {/if}
            </td>
          </tr>
        {/foreach}
      </tbody>
    </table>
  {/if}
{/block}
