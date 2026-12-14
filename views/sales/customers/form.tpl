<div class="panel">
    <p>
        <strong>Customer code:</strong>
        {if isset($data.customer.customer_code)}
            {$data.customer.customer_code}
        {else}
            Generated automatically when saved
        {/if}
    </p>

    <form method="post" action="{$data.formUrl}">
        <input type="hidden" name="csrf_token" value="{$csrf}">
        <input type="hidden" name="action_reference"
               value="{$data.actionReference}">

        {foreach $data.fields as $field}
            <label>
                {$field.label}{if $field.required} *{/if}
                <input type="{$field.type}"
                       name="{$field.name}"
                       maxlength="{$field.maxLength}"
                       value="{$data.customer[$field.name]}"
                       {if $field.name === 'customer_name'}
                       pattern="[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} '\u2019\-]*\p{ldelim}L{rdelim}[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} '\u2019\-]*"
                       title="Use letters, spaces, hyphens and apostrophes only."
                       {elseif $field.name === 'contact_name'}
                       pattern="(?:[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} '\u2019\-]*\p{ldelim}L{rdelim}[\p{ldelim}L{rdelim}\p{ldelim}M{rdelim} '\u2019\-]*)?"
                       title="Use letters, spaces, hyphens and apostrophes only."
                       {elseif $field.name === 'phone_number'}
                       inputmode="numeric" minlength="10" pattern="[0-9]{ldelim}10{rdelim}"
                       title="Enter exactly 10 digits (0-9), without spaces or punctuation."
                       {/if}
                       {if $field.required}required{/if}>
                {if $field.name === 'customer_name'}
                    <small>Letters, spaces, hyphens and apostrophes only. Digits are not allowed.</small>
                {elseif $field.name === 'contact_name'}
                    <small>Optional. Letters, spaces, hyphens and apostrophes only.</small>
                {elseif $field.name === 'phone_number'}
                    <small>Exactly 10 digits, without spaces or punctuation.</small>
                {/if}
            </label>
        {/foreach}

        <label>
            Payment terms
            <select name="payment_terms">
                <option value="DUE_ON_RECEIPT"
                    {if $data.customer.payment_terms === 'DUE_ON_RECEIPT'}selected{/if}>
                    Due on receipt
                </option>
                <option value="NET_15"
                    {if $data.customer.payment_terms === 'NET_15'}selected{/if}>
                    Net 15 days
                </option>
                <option value="NET_30"
                    {if $data.customer.payment_terms === 'NET_30'}selected{/if}>
                    Net 30 days
                </option>
            </select>
        </label>

        <label>
            Status
            <select name="is_active">
                <option value="T"
                    {if $data.customer.is_active === 'T'}selected{/if}>
                    Active
                </option>
                <option value="F"
                    {if $data.customer.is_active === 'F'}selected{/if}>
                    Inactive
                </option>
            </select>
        </label>

        <label>
            Notes
            <textarea name="notes" maxlength="500">{$data.customer.notes}</textarea>
        </label>

        <button type="submit">Save customer</button>
        <a href="{$data.listUrl}">Cancel</a>
    </form>
</div>
