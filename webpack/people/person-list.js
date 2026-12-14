/* JS for People List moved from template
   This file contains the initialization and filter wiring previously inline
   in src/v2/templates/people/person-list.php
*/
import $ from "jquery";
import "tom-select/dist/css/tom-select.bootstrap5.css";
import "./person-list.css";
import TomSelect from "tom-select";

// Expose TomSelect to global scope for inline template initialization
window.TomSelect = TomSelect;

// Expose a global initializer for server-rendered variables
window.initializePeopleListFromServer = (serverVars) => {
  const { RoleList, PropertyList, CustomList, GroupList } = serverVars;

  // Classification — each entry is {id, name}; use the real DB OptionId as the
  // option value so that setValue(optionId) from URL params maps correctly (issue #9182).
  if (Array.isArray(serverVars.ClassificationList)) {
    for (let i = 0; i < serverVars.ClassificationList.length; i++) {
      const item = serverVars.ClassificationList[i];
      $("<option>").val(item.id).text(item.name).appendTo(".filter-Classification");
    }
  }

  if (Array.isArray(serverVars.GradeList)) {
    for (const item of serverVars.GradeList) {
      $("<option>").val(item.id).text(item.name).appendTo(".filter-Grade");
    }
  }

  // Role — same {id, name} structure; use OptionId as value for consistent URL → filter mapping.
  if (Array.isArray(RoleList)) {
    for (let i = 0; i < RoleList.length; i++) {
      const item = RoleList[i];
      $("<option>").val(item.id).text(item.name).appendTo(".filter-Role");
    }
  }

  // Properties
  if (Array.isArray(PropertyList)) {
    for (let i = 0; i < PropertyList.length; i++) {
      $("<option>").val(i).text(PropertyList[i]).appendTo(".filter-Properties");
    }
  }

  // CustomList can be an object (mapping) - use the keys for the dropdown
  const CustomListKeys = Array.isArray(CustomList) ? CustomList : Object.keys(CustomList || {});
  for (let i = 0; i < CustomListKeys.length; i++) {
    $("<option>").val(i).text(CustomListKeys[i]).appendTo(".filter-Custom");
  }

  // Family Status (use server-provided, localized list when available)
  const FamilyStatusList = Array.isArray(serverVars.FamilyStatusList)
    ? serverVars.FamilyStatusList
    : ["Active", "Inactive"];
  for (let i = 0; i < FamilyStatusList.length; i++) {
    $("<option>").val(FamilyStatusList[i]).text(FamilyStatusList[i]).appendTo(".filter-FamilyStatus");
  }

  // Groups
  if (Array.isArray(GroupList)) {
    for (let i = 0; i < GroupList.length; i++) {
      $("<option>").val(i).text(GroupList[i]).appendTo(".filter-Group");
    }
  }

  // Note: TomSelect initialization and initial filter value setting is handled inline in person-list.php
  // This webpack bundle only handles populating the select options
};

const FILTER_PARAM = "f-";
const EXCLUDE_PARAM = "x-";
const TABLE_PARAMS = ["sort", "page", "q"];

const paramKey = (colName) => colName.replace(/\s+/g, "");

const filterState = (instances) =>
  Object.fromEntries(
    Object.entries(instances).map(([colName, instance]) => [
      paramKey(colName),
      { values: [].concat(instance.ts.getValue() || []).map(String), exclude: instance.exclude.checked },
    ]),
  );

const sameFilter = (a, b) =>
  a.exclude === b.exclude && a.values.length === b.values.length && a.values.every((v, i) => v === b.values[i]);

const orderParam = (table) =>
  table
    .order()
    .map(([column, dir]) => `${column}.${dir}`)
    .join(",");

function showActiveFilterCount(instances) {
  const badge = document.getElementById("people-filter-count");
  if (!badge) return;
  const active = Object.values(instances).filter(
    (instance) => [].concat(instance.ts.getValue() || []).length > 0,
  ).length;
  badge.querySelector("[data-count]").textContent = String(active);
  badge.classList.toggle("d-none", active === 0);
}

function restoreFromUrl(instances, table) {
  const params = new URLSearchParams(window.location.search);
  for (const [colName, instance] of Object.entries(instances)) {
    const key = paramKey(colName);
    if (!params.has(FILTER_PARAM + key) && !params.has(EXCLUDE_PARAM + key)) continue;
    instance.exclude.checked = params.get(EXCLUDE_PARAM + key) === "1";
    const values = params.getAll(FILTER_PARAM + key).filter((v) => v !== "");
    if (params.has(FILTER_PARAM + key)) {
      instance.ts.setValue(values, false);
    } else {
      instance.exclude.dispatchEvent(new Event("change"));
    }
  }

  const sort = (params.get("sort") || "")
    .split(",")
    .map((part) => part.split("."))
    .filter(([column, dir]) => /^\d+$/.test(column) && (dir === "asc" || dir === "desc"))
    .map(([column, dir]) => [Number(column), dir]);
  if (sort.length > 0) table.order(sort);
  if (params.has("q")) table.search(params.get("q"));
  table.draw();

  const page = Number.parseInt(params.get("page") || "", 10);
  if (page > 1) table.page(page - 1).draw(false);
}

/**
 * Keeps the people list's filters, sort, search and page in the address bar, so a reload,
 * the Back button or a shared link returns to the same list. Only values that differ from
 * the page's defaults are written.
 */
window.persistPeopleListStateInUrl = (instances, table) => {
  const defaults = filterState(instances);
  const defaultOrder = orderParam(table);

  restoreFromUrl(instances, table);

  const write = () => {
    const url = new URL(window.location.href);
    const params = url.searchParams;
    for (const key of [...params.keys()]) {
      if (key.startsWith(FILTER_PARAM) || key.startsWith(EXCLUDE_PARAM) || TABLE_PARAMS.includes(key))
        params.delete(key);
    }
    for (const [key, state] of Object.entries(filterState(instances))) {
      if (sameFilter(state, defaults[key])) continue;
      if (state.values.length === 0) params.set(FILTER_PARAM + key, "");
      for (const value of state.values) params.append(FILTER_PARAM + key, value);
      if (state.exclude) params.set(EXCLUDE_PARAM + key, "1");
    }
    if (orderParam(table) !== defaultOrder) params.set("sort", orderParam(table));
    if (table.search()) params.set("q", table.search());
    if (table.page() > 0) params.set("page", String(table.page() + 1));
    window.history.replaceState(window.history.state, "", url);
    showActiveFilterCount(instances);
  };

  for (const instance of Object.values(instances)) {
    instance.ts.on("change", write);
    instance.exclude.addEventListener("change", write);
  }
  table.on("order.dt search.dt page.dt", write);
  showActiveFilterCount(instances);
};

export default window.initializePeopleListFromServer;
