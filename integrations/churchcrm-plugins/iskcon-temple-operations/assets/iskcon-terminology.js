(function () {
  "use strict";

  const replacements = new Map([
    ["ChurchCRM Dashboard", "ISKCON Community Dashboard"],
    ["Church Info", "Temple Details"],
    ["Church Information", "Temple Information"],
    ["Add Church Event", "Add Temple Event"],
    ["Sunday School", "Vidya Classes"],
    ["Pastoral Care", "Devotee Care"],
    ["Finance", "Seva Contributions"],
    ["Finance Dashboard", "Seva Contributions Dashboard"],
    ["Fundraiser", "Seva Campaigns"],
    ["Donations", "Seva Contributions"],
    ["Donation Funds", "Seva Funds"],
    ["Fundraisers", "Seva Campaigns"],
    ["Pledges", "Seva Pledges"],
    ["Pledge Dashboard", "Seva Pledge Dashboard"],
    ["Manage Donations and Finance", "Manage Seva Contributions and Finance"],
    ["Manage donations, pledges, and financial records", "Manage seva contributions, pledges, and financial records"],
    ["Add Payment", "Record Contribution"],
    ["YTD Payments", "YTD Contributions"],
    ["Total Payments", "Total Contributions"],
    ["Donor Families", "Contributor Families"],
    ["Review Donation Funds", "Review Seva Funds"],
  ]);

  function updateVisibleLabels() {
    const roots = document.querySelectorAll("#sidebar, header.navbar, .page-header, .page-body, .page-title");
    roots.forEach(function (root) {
      const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      let node = walker.nextNode();
      while (node) {
        const value = node.nodeValue.trim();
        if (replacements.has(value)) {
          node.nodeValue = node.nodeValue.replace(value, replacements.get(value));
        }
        node = walker.nextNode();
      }
    });
  }

  function addTempleIdentity() {
    const header = document.querySelector(".navbar-brand, .navbar .navbar-nav");
    if (!header || document.querySelector(".iskcon-temple-identity")) {
      return;
    }
    const identity = document.createElement("span");
    identity.className = "iskcon-temple-identity";
    identity.textContent = "Temple CRM";
    header.appendChild(identity);
  }

  function addTempleOperationsShortcut() {
    const sidebarList = document.querySelector("#sidebar > .container-fluid > #sidebar-menu > .navbar-nav");
    const source = document.querySelector('a[href$="/plugins/iskcon-temple-operations/staff"]');
    if (!sidebarList || !source || document.querySelector(".iskcon-ops-nav")) {
      return;
    }
    const item = document.createElement("li");
    item.className = "nav-item iskcon-ops-nav";
    const row = document.createElement("div");
    row.className = "d-flex align-items-center";
    const link = document.createElement("a");
    link.className = "nav-link flex-fill";
    link.href = source.href;
    const iconWrap = document.createElement("span");
    iconWrap.className = "nav-link-icon d-inline-block";
    const icon = document.createElement("i");
    icon.className = "fa-solid fa-gopuram";
    iconWrap.appendChild(icon);
    const title = document.createElement("span");
    title.className = "nav-link-title";
    title.textContent = "Temple Operations";
    link.append(iconWrap, title);
    row.appendChild(link);
    item.appendChild(row);
    const dashboardItem = sidebarList.querySelector(":scope > .nav-item");
    if (dashboardItem && dashboardItem.nextSibling) {
      sidebarList.insertBefore(item, dashboardItem.nextSibling);
    } else {
      sidebarList.prepend(item);
    }
  }

  function initialize() {
    document.body.classList.add("iskcon-temple-crm");
    updateVisibleLabels();
    addTempleIdentity();
    addTempleOperationsShortcut();
    if (document.title.includes("ChurchCRM")) {
      document.title = document.title.replace("ChurchCRM", "ISKCON Temple CRM");
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initialize, { once: true });
  } else {
    initialize();
  }
})();
