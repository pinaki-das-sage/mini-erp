// vehicles: table rendering, dialogs and feature-specific interactions.
export function initVehicles(context) {
  const {
    apiRequest,
    openRecord,
    capabilities,
    getField,
    textCell,
    activeCell,
    formatKilograms,
    errorMessage,
    setFormError,
    setListMessage,
    makeButton,
    showDialog,
    closeDialog,
    loadList
  } = context;
  const renderVehicles = (items) => {
    const body = document.querySelector('#vehicles-table-body');
    body.replaceChildren();
    for (const vehicle of items) {
      const row = document.createElement('tr');
      textCell(row, getField(vehicle, 'VEHICLE_CODE', 'vehicle_code'));
      textCell(row, getField(vehicle, 'REGISTRATION_NUMBER', 'registration_number'));
      textCell(row, getField(vehicle, 'DESCRIPTION', 'description'));
      textCell(row, formatKilograms(getField(vehicle, 'CAPACITY', 'capacity')));
      const inactive = getField(vehicle, 'is_active', 'ISACTIVE', 'active') === 'F';
      const assigned = vehicle.assignment_status === 'ASSIGNED';
      activeCell(row, getField(vehicle, 'is_active', 'ISACTIVE', 'active'));
      textCell(row, inactive ? '-' : ({ ASSIGNED: 'Assigned', AVAILABLE: 'Available' }[vehicle.assignment_status] || '-'));
      const actionsCell = document.createElement('td');
      actionsCell.className = 'logistics-actions';
      actionsCell.append(makeButton('View', 'button-secondary', () => openRecord('vehicles', vehicle.id)));
      if (capabilities.vehicles.update) {
        actionsCell.append(makeButton('Edit', 'button-secondary', () => openVehicleDialog('update', vehicle.id)));
      }
      if (capabilities.vehicles.delete) {
        const deleteButton = makeButton('Delete', 'button-danger', () => deleteVehicle(vehicle));
        deleteButton.disabled = inactive || assigned;
        deleteButton.title = inactive ? 'Vehicle is already inactive.' : assigned ? 'Assigned vehicles cannot be deleted.' : 'Deactivate this vehicle and keep its history.';
        actionsCell.append(deleteButton);
      }
      if (actionsCell.children.length === 0) actionsCell.textContent = '-';
      row.append(actionsCell);
      body.append(row);
    }
  };


  const vehicleDialog = document.querySelector('#vehicle-dialog');
  const vehicleForm = document.querySelector('#vehicle-form');
  // Apply hints here too so older server-rendered templates still show them.
  for (const [name, placeholder] of Object.entries({
    vehicle_code: 'e.g. 301',
    registration_number: 'e.g. KA01AB1234',
    capacity_kg: '5 - 2000 KG',
    description: 'e.g. Refrigerated delivery truck',
  })) {
    vehicleForm.elements[name].placeholder = placeholder;
  }

  const vehicleSubmit = document.querySelector('#vehicle-submit-button');
  const description = vehicleForm.elements.description;
  const updateDescriptionCount = () => { document.querySelector('#vehicle-description-count').textContent = (255 - description.value.length) + ' characters remaining'; };
  description.addEventListener('input', updateDescriptionCount);


  const populateVehicleForm = (vehicle = null) => {
    vehicleForm.elements.vehicle_code.value = vehicle?.vehicle_code ?? '';
    vehicleForm.elements.registration_number.value = vehicle?.registration_number ?? '';
    vehicleForm.elements.description.value = vehicle?.description ?? '';
    vehicleForm.elements.capacity_kg.value = vehicle?.capacity ?? '';
    vehicleForm.elements.isactive.value = vehicle?.is_active ?? 'T';
    updateDescriptionCount();
  };

  const openVehicleDialog = async (mode, vehicleId = null) => {
    setFormError(document.querySelector('#vehicle-form-error'), '');
    vehicleForm.reset();
    vehicleForm.dataset.mode = mode;
    vehicleForm.dataset.vehicleId = vehicleId === null ? '' : String(vehicleId);
    for (const name of ['vehicle_code', 'registration_number']) {
      const input = vehicleForm.elements[name];
      input.closest('label').hidden = mode === 'update';
      input.disabled = mode === 'update';
    }
    document.querySelector('#vehicle-dialog-title').textContent = mode === 'create' ? 'Create Vehicle' : 'Edit Vehicle';
    vehicleSubmit.textContent = mode === 'create' ? 'Create Vehicle' : 'Save Vehicle';
    vehicleSubmit.disabled = true;
    if (mode === 'update') {
      try {
        populateVehicleForm(await apiRequest(`/vehicles/${encodeURIComponent(vehicleId)}`));
      } catch (error) {
        setListMessage('vehicles', errorMessage(error), true);
        vehicleSubmit.disabled = false;
        return;
      }
    } else {
      populateVehicleForm();
    }
    showDialog(vehicleDialog);
    vehicleSubmit.disabled = false;
  };

  document.querySelector('#create-vehicle-button').addEventListener('click', () => openVehicleDialog('create'));
  vehicleForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    setFormError(document.querySelector('#vehicle-form-error'), '');
    if (!vehicleForm.reportValidity()) return;
    const isCreate = vehicleForm.dataset.mode === 'create';
    const payload = {
      description: vehicleForm.elements.description.value.trim() || null,
      capacity: vehicleForm.elements.capacity_kg.value,
      is_active: vehicleForm.elements.isactive.value,
    };
    if (isCreate) {
      payload.vehicle_code = Number(vehicleForm.elements.vehicle_code.value);
      payload.registration_number = vehicleForm.elements.registration_number.value.trim();
    }
    vehicleSubmit.disabled = true;
    try {
      const path = isCreate ? '/vehicles' : `/vehicles/${encodeURIComponent(vehicleForm.dataset.vehicleId)}/update`;
      const result = await apiRequest(path, { method: 'POST', payload });
      closeDialog(vehicleDialog);
      vehicleForm.reset();
      if (await loadList('vehicles')) {
        setListMessage('vehicles', `Vehicle ${result.vehicle_code ?? payload.vehicle_code} was ${isCreate ? 'created' : 'updated'} successfully.`);
      }
    } catch (error) {
      setFormError(document.querySelector('#vehicle-form-error'), errorMessage(error));
    } finally {
      vehicleSubmit.disabled = false;
    }
  });

  const deleteVehicle = async (vehicle) => {
    if (getField(vehicle, 'is_active', 'ISACTIVE', 'active') === 'F' || vehicle.assignment_status === 'ASSIGNED') return;
    if (!window.confirm(`Delete Vehicle ${vehicle.vehicle_code} (${vehicle.registration_number})? This makes the vehicle inactive and preserves its record and trip history.`)) return;
    const button = [...document.querySelectorAll('#vehicles-table-body button')].find((item) => {
      return item.textContent === 'Delete'
        && item.closest('tr')?.firstElementChild?.textContent === String(vehicle.vehicle_code);
    });
    const actionRow = button?.closest('tr');
    const actionButtons = actionRow ? [...actionRow.querySelectorAll('button')] : [];
    for (const actionButton of actionButtons) actionButton.disabled = true;
    try {
      const result = await apiRequest(`/vehicles/${encodeURIComponent(vehicle.id)}/delete`, { method: 'POST', payload: {} });
      if (result.deactivated !== true) {
        throw new Error('The server did not confirm vehicle deactivation. Refresh and check its state.');
      }
      if (await loadList('vehicles')) {
        setListMessage('vehicles', `Vehicle ${vehicle.vehicle_code} was deactivated.`);
      }
    } catch (error) {
      // Availability may have changed after this row was loaded.
      if (error.status === 409) await loadList('vehicles');
      setListMessage('vehicles', errorMessage(error), true);
    } finally {
      if (actionRow?.isConnected) {
        for (const actionButton of actionButtons) actionButton.disabled = false;
      }
    }
  };


  return { renderVehicles };
}
