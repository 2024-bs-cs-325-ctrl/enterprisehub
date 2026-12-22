<div class="page-header">
    <div><h1>Subscription plans</h1><p class="subtitle">Prices and limits offered to companies. Changing a plan never alters existing subscriptions.</p></div>
    <button class="btn btn-primary" id="plan-new"><i class="bi bi-plus-lg me-1"></i>New plan</button>
</div>
<div class="card"><div id="plans-table"></div></div>

<div class="modal fade" id="plan-modal" tabindex="-1" aria-labelledby="plan-modal-title">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form id="plan-form" novalidate>
            <div class="modal-header"><h5 class="modal-title" id="plan-modal-title">Plan</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div data-form-alert class="alert d-none"></div>
                <div class="row g-3">
                    <div class="col-5"><label class="form-label" for="p-code">Code *</label><input id="p-code" name="code" class="form-control" maxlength="30" placeholder="e.g. growth"></div>
                    <div class="col-7"><label class="form-label" for="p-name">Name *</label><input id="p-name" name="name" class="form-control" maxlength="80"></div>
                    <div class="col-12"><label class="form-label" for="p-desc">Description</label><input id="p-desc" name="description" class="form-control" maxlength="255"></div>
                    <div class="col-6"><label class="form-label" for="p-price">Monthly price *</label><input id="p-price" name="price_monthly" type="number" step="0.01" min="0" class="form-control"></div>
                    <div class="col-6"><label class="form-label" for="p-users">Max users *</label><input id="p-users" name="max_users" type="number" min="1" class="form-control"></div>
                    <div class="col-6"><label class="form-label" for="p-emp">Max employees *</label><input id="p-emp" name="max_employees" type="number" min="1" class="form-control"></div>
                    <div class="col-6"><label class="form-label" for="p-wh">Max warehouses *</label><input id="p-wh" name="max_warehouses" type="number" min="1" class="form-control"></div>
                    <div class="col-12 form-check form-switch ms-2"><input class="form-check-input" type="checkbox" id="p-active" name="is_active" value="1"><label class="form-check-label" for="p-active">Offered to new companies</label></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save plan</button></div>
        </form>
    </div></div>
</div>
