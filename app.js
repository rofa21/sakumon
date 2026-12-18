document.addEventListener("DOMContentLoaded", () => {
  const paginatedTables = Array.from(document.querySelectorAll("[data-pagination-table]"));
  const renderPagination = (table) => {
    const pageSize = Number(table.dataset.pageSize);
    const rows = Array.from(table.querySelectorAll("[data-pagination-row]"));
    const visibleRows = rows.filter((row) => (
      row.dataset.searchHidden !== "true" && row.dataset.filterHidden !== "true"
    ));
    const pageCount = Math.max(1, Math.ceil(visibleRows.length / pageSize));
    const requestedPage = Number(table.dataset.currentPage || "1");
    const currentPage = Math.min(Math.max(1, Number.isInteger(requestedPage) ? requestedPage : 1), pageCount);
    const controls = table.nextElementSibling;
    const previousButton = controls.querySelector("[data-page-prev]");
    const nextButton = controls.querySelector("[data-page-next]");

    table.dataset.currentPage = String(currentPage);
    rows.forEach((row) => {
      row.hidden = true;
    });
    visibleRows
      .slice((currentPage - 1) * pageSize, currentPage * pageSize)
      .forEach((row) => {
        row.hidden = false;
      });

    controls.hidden = visibleRows.length <= pageSize;
    previousButton.disabled = currentPage === 1;
    nextButton.disabled = currentPage === pageCount;
    controls.querySelector("[data-page-status]").textContent = `${currentPage} / ${pageCount}`;

    const emptyState = controls.nextElementSibling;
    if (emptyState && emptyState.matches("[data-filter-empty]")) {
      emptyState.hidden = visibleRows.length !== 0;
    }
  };

  paginatedTables.forEach((table) => {
    const controls = table.nextElementSibling;
    controls.querySelector("[data-page-prev]").addEventListener("click", () => {
      table.dataset.currentPage = String(Number(table.dataset.currentPage) - 1);
      renderPagination(table);
    });
    controls.querySelector("[data-page-next]").addEventListener("click", () => {
      table.dataset.currentPage = String(Number(table.dataset.currentPage) + 1);
      renderPagination(table);
    });
    renderPagination(table);
  });

  let clearTransactionSelection = () => {};
  const filterPanel = document.querySelector("[data-table-filters]");
  if (filterPanel) {
    const dateFrom = filterPanel.querySelector("[data-filter-date-from]");
    const dateTo = filterPanel.querySelector("[data-filter-date-to]");
    const selectAllFiltered = filterPanel.querySelector("[data-select-filtered]");
    const error = filterPanel.querySelector("[data-filter-error]");
    const status = filterPanel.querySelector("[data-filter-status]");
    const bulkDeleteForm = filterPanel.querySelector("[data-bulk-delete-form]");
    const bulkIdsInput = bulkDeleteForm.querySelector("[data-bulk-transaction-ids]");
    const bulkDeleteButton = bulkDeleteForm.querySelector("[data-bulk-delete-button]");
    const selectedCount = bulkDeleteForm.querySelector("[data-selected-count]");
    const selectionStatus = bulkDeleteForm.querySelector("[data-selection-status]");
    const rowCheckboxes = Array.from(document.querySelectorAll("[data-delete-select]"));
    const tableMasters = Array.from(document.querySelectorAll("[data-select-table]"));
    const selectedTransactionIds = new Set();

    const transactionIdsFor = (checkbox) => {
      const row = checkbox.closest("tr");
      return row.dataset.transactionIds.split(",").filter(Boolean);
    };

    const rowMatchesCurrentFilters = (checkbox) => {
      const row = checkbox.closest("tr");
      return row.dataset.filterHidden !== "true" && row.dataset.searchHidden !== "true";
    };

    const syncMasterCheckbox = (master, checkboxes) => {
      const allChecked = checkboxes.length > 0
        && checkboxes.every((checkbox) => checkbox.checked && !checkbox.indeterminate);
      const someChecked = checkboxes.some((checkbox) => checkbox.checked || checkbox.indeterminate);
      master.checked = allChecked;
      master.indeterminate = someChecked && !allChecked;
      master.disabled = checkboxes.length === 0;
    };

    const updateSelectionUI = () => {
      rowCheckboxes.forEach((checkbox) => {
        const ids = transactionIdsFor(checkbox);
        const selectedIds = ids.filter((id) => selectedTransactionIds.has(id));
        checkbox.checked = ids.length > 0 && selectedIds.length === ids.length;
        checkbox.indeterminate = selectedIds.length > 0 && selectedIds.length < ids.length;
      });

      const eligibleCheckboxes = rowCheckboxes.filter(rowMatchesCurrentFilters);
      syncMasterCheckbox(selectAllFiltered, eligibleCheckboxes);
      tableMasters.forEach((master) => {
        const table = master.closest("table");
        const tableCheckboxes = eligibleCheckboxes.filter((checkbox) => table.contains(checkbox));
        syncMasterCheckbox(master, tableCheckboxes);
      });

      bulkIdsInput.value = JSON.stringify(Array.from(selectedTransactionIds));
      selectedCount.textContent = String(selectedTransactionIds.size);
      bulkDeleteButton.disabled = selectedTransactionIds.size === 0;
      selectionStatus.textContent = selectedTransactionIds.size === 0
        ? "Belum ada transaksi dipilih."
        : `${selectedTransactionIds.size} transaksi dipilih.`;
    };

    const clearSelection = () => {
      selectedTransactionIds.clear();
      updateSelectionUI();
    };
    clearTransactionSelection = clearSelection;

    rowCheckboxes.forEach((checkbox) => {
      checkbox.addEventListener("change", () => {
        transactionIdsFor(checkbox).forEach((id) => {
          if (checkbox.checked) {
            selectedTransactionIds.add(id);
          } else {
            selectedTransactionIds.delete(id);
          }
        });
        updateSelectionUI();
      });
    });

    tableMasters.forEach((master) => {
      master.addEventListener("change", () => {
        const table = master.closest("table");
        rowCheckboxes
          .filter((checkbox) => table.contains(checkbox) && rowMatchesCurrentFilters(checkbox))
          .forEach((checkbox) => {
            transactionIdsFor(checkbox).forEach((id) => {
              if (master.checked) {
                selectedTransactionIds.add(id);
              } else {
                selectedTransactionIds.delete(id);
              }
            });
          });
        updateSelectionUI();
      });
    });

    selectAllFiltered.addEventListener("change", () => {
      rowCheckboxes.forEach((checkbox) => {
        if (!rowMatchesCurrentFilters(checkbox)) return;
        transactionIdsFor(checkbox).forEach((id) => {
          if (selectAllFiltered.checked) {
            selectedTransactionIds.add(id);
          } else {
            selectedTransactionIds.delete(id);
          }
        });
      });
      updateSelectionUI();
    });

    bulkDeleteForm.addEventListener("submit", (event) => {
      const count = selectedTransactionIds.size;
      if (count === 0 || !window.confirm(`Hapus ${count} transaksi yang dipilih? Tindakan ini tidak dapat dibatalkan.`)) {
        event.preventDefault();
      }
    });

    const applyFilters = () => {
      const startDate = dateFrom.value;
      const endDate = dateTo.value;
      if (startDate && endDate && startDate > endDate) {
        error.textContent = "Tanggal awal tidak boleh melewati tanggal akhir. Hasil belum diperbarui.";
        error.hidden = false;
        selectedTransactionIds.clear();
        updateSelectionUI();
        return;
      }

      error.hidden = true;
      selectedTransactionIds.clear();
      let totalRows = 0;
      let matchingRows = 0;

      paginatedTables.forEach((table) => {
        table.dataset.currentPage = "1";
        const rows = Array.from(table.querySelectorAll("[data-pagination-row]"));
        rows.forEach((row) => {
          totalRows += 1;
          const dateMatches = (!startDate || row.dataset.date >= startDate)
            && (!endDate || row.dataset.date <= endDate);
          row.dataset.filterHidden = String(!dateMatches);
          if (dateMatches) matchingRows += 1;
        });
        renderPagination(table);
      });

      status.textContent = totalRows === 0
        ? "Belum ada baris transaksi yang bisa difilter di halaman ini."
        : `Rentang tanggal menampilkan ${matchingRows} dari ${totalRows} baris.`;
      updateSelectionUI();
    };

    dateFrom.addEventListener("change", applyFilters);
    dateTo.addEventListener("change", applyFilters);

    filterPanel.querySelector("[data-filter-reset]").addEventListener("click", () => {
      dateFrom.value = "";
      dateTo.value = "";
      applyFilters();
    });

    updateSelectionUI();
    applyFilters();
  }

  const search = document.querySelector("#transactionSearch");
  const rows = Array.from(document.querySelectorAll("[data-transaction-row]"));

  if (search) {
    search.addEventListener("input", () => {
      const query = search.value.trim().toLocaleLowerCase("id");

      rows.forEach((row) => {
        const matches = row.textContent.toLocaleLowerCase("id").includes(query);
        row.dataset.searchHidden = String(!matches);
      });

      const table = search.closest(".table-card").querySelector("[data-pagination-table]");
      if (table) {
        clearTransactionSelection();
        table.dataset.currentPage = "1";
        renderPagination(table);
      }
    });
  }

  const transactionType = document.querySelector("#transactionType");
  const categorySelect = document.querySelector("#transactionCategory");
  const paymentMethodSelect = document.querySelector("#transactionPaymentMethod");
  const cashIncomeTransferHint = document.querySelector("#cashIncomeTransferHint");
  const categoryOptions = categorySelect
    ? Array.from(categorySelect.options).filter((option) => option.value !== "")
    : [];

  const updateCategories = () => {
    if (!transactionType || !categorySelect) return;
    const type = transactionType.value;
    categoryOptions.forEach((option) => {
      option.hidden = option.dataset.type !== type;
    });
    const selectedOption = categoryOptions.find((option) => (
      option.value === categorySelect.value && option.dataset.type === type
    ));
    const firstAvailable = categoryOptions.find((option) => option.dataset.type === type);
    if (!selectedOption && firstAvailable) categorySelect.value = firstAvailable.value;
  };

  if (transactionType && categorySelect) {
    transactionType.addEventListener("change", updateCategories);
    updateCategories();
  }

  const updateCashIncomeTransferHint = () => {
    if (!transactionType || !paymentMethodSelect || !cashIncomeTransferHint) return;
    cashIncomeTransferHint.hidden = !(
      transactionType.value === "income" && paymentMethodSelect.value === "cash"
    );
  };

  if (transactionType && paymentMethodSelect && cashIncomeTransferHint) {
    transactionType.addEventListener("change", updateCashIncomeTransferHint);
    paymentMethodSelect.addEventListener("change", updateCashIncomeTransferHint);
    updateCashIncomeTransferHint();
  }

  const mobileMenu = document.querySelector("#mobileMenu");
  if (mobileMenu && window.bootstrap && window.bootstrap.Offcanvas) {
    mobileMenu.querySelectorAll("a[href]").forEach((link) => {
      link.addEventListener("click", () => {
        const target = new URL(link.href, window.location.href);
        if (target.pathname === window.location.pathname) {
          window.bootstrap.Offcanvas.getOrCreateInstance(mobileMenu).hide();
        }
      });
    });
  }

  const budgetModal = document.querySelector("#budgetModal");
  if (budgetModal) {
    budgetModal.addEventListener("show.bs.modal", (event) => {
      const button = event.relatedTarget;
      if (!button) return;
      budgetModal.querySelector("#budgetCategory").value = button.dataset.category;
      budgetModal.querySelector("#budgetCategoryName").textContent = button.dataset.name;
      budgetModal.querySelector("#budgetAmount").value = button.dataset.amount;
    });
  }

  const budgetChartCanvas = document.querySelector("#budgetUsageChart");
  if (budgetChartCanvas && window.Chart) {
    const usedPercent = Number(budgetChartCanvas.dataset.usedPercent);
    const remainingPercent = Number(budgetChartCanvas.dataset.remainingPercent);
    const actualPercent = Number(budgetChartCanvas.dataset.actualPercent);
    const usedColor = budgetChartCanvas.dataset.color;

    new window.Chart(budgetChartCanvas, {
      type: "doughnut",
      data: {
        labels: [`Terpakai ${usedPercent}%`, `Sisa limit ${remainingPercent}%`],
        datasets: [{
          data: [usedPercent, remainingPercent],
          backgroundColor: [usedColor, "#e8edf3"],
          borderColor: "#ffffff",
          borderWidth: 3,
          hoverOffset: 5
        }]
      },
      options: {
        maintainAspectRatio: false,
        cutout: "74%",
        plugins: {
          legend: {
            position: "bottom",
            labels: { usePointStyle: true, padding: 18 }
          },
          tooltip: {
            callbacks: {
              label(context) {
                return `${context.label} · pemakaian aktual ${actualPercent}%`;
              }
            }
          }
        }
      }
    });
  }

  document.querySelectorAll("[data-confirm-delete]").forEach((form) => {
    form.addEventListener("submit", (event) => {
      const message = form.dataset.confirmMessage || "Hapus transaksi ini? Tindakan ini tidak dapat dibatalkan.";
      if (!window.confirm(message)) {
        event.preventDefault();
      }
    });
  });
});
