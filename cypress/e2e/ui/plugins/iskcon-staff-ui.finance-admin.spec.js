/// <reference types="cypress" />

// Slice 6: finance and admin.

const PLUGIN_ID = "iskcon-staff-ui";
// cypress-axe's default path to axe-core resolves outside the repo in CI, so name it from the project root.
const AXE = { axeCorePath: "node_modules/axe-core/axe.min.js" };
const WCAG_AA = { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] } };
const VIEWPORTS = [
    [390, 844],
    [768, 1024],
    [1440, 900],
];

// Collect each violation's rule and elements so a failure names them in the CI report.
const checkA11yNamed = (context, width) => {
    const found = [];
    cy.checkA11y(
        context,
        WCAG_AA,
        (violations) => {
            violations.forEach((v) => {
                const nodes = v.nodes.map((n) => {
                    // For contrast, name the colours axe measured so a failure says what to change.
                    const d = v.id === "color-contrast" ? n.any[0]?.data : null;
                    const colours = d ? ` [${d.fgColor} on ${d.bgColor}, ${d.contrastRatio}]` : "";
                    return n.target.join(" ") + colours;
                });
                found.push(`${v.id} (${v.impact}) at ${width}px: ${nodes.join(", ")}`);
            });
        },
        true,
    );
    cy.then(() => {
        if (found.length > 0) {
            throw new Error(`axe WCAG 2.2 AA violations: ${found.join(" | ")}`);
        }
    });
};

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

const checkPage = (path, ready) => {
    VIEWPORTS.forEach(([width, height]) => {
        cy.viewport(width, height);
        cy.visit(path);
        cy.get(ready, { timeout: 15000 }).first().should("be.visible");
        // Let fades and other finite transitions end, so axe measures the settled colours.
        cy.document().then((doc) =>
            Promise.all(
                doc
                    .getAnimations()
                    .filter((a) => a.effect?.getComputedTiming().iterations !== Number.POSITIVE_INFINITY)
                    .map((a) => a.finished.catch(() => null)),
            ),
        );
        cy.injectAxe(AXE);
        checkA11yNamed(".page-body", width);
    });
};

describe("ISKCON staff UI: finance and admin", () => {
    let wasActive;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(true);
    });

    after(() => {
        setPluginActive(wasActive);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("names the deposit checkboxes and row menus", () => {
        // All Time: the list opens on the current fiscal year, and the seed deposits are older,
        // so without it the rows depend on another spec in the same shard adding a deposit.
        cy.visit("/finance/deposit/search?fyid=0");
        cy.get("#selectAllCheckbox").should("have.attr", "aria-label");
        cy.get("#depositsTable tbody [data-bs-toggle='dropdown']")
            .should("have.length.greaterThan", 0)
            .each(($button) => {
                expect($button.attr("aria-label")).to.match(/\S+: \S+/);
            });
    });

    it("labels every field of a payment's fund row", () => {
        cy.visit("/finance/pledge/new?type=Payment");
        cy.get("#fundRows .fund-row")
            .first()
            .within(() => {
                cy.get(".fund-select, .fund-amount, .fund-comment, .remove-fund-row").each(($field) => {
                    expect($field.attr("aria-label"), $field.attr("class")).to.match(/\S/);
                });
            });
    });

    it("passes the WCAG 2.2 AA checks on the finance dashboard", () => {
        checkPage("/finance/", "#current-work");
    });

    it("passes the WCAG 2.2 AA checks on the deposit list", () => {
        checkPage("/finance/deposit/search", "#depositsTable");
    });

    it("passes the WCAG 2.2 AA checks on a deposit", () => {
        checkPage("/finance/deposit/5", "#saveDeposit");
    });

    it("passes the WCAG 2.2 AA checks when adding a payment", () => {
        checkPage("/finance/pledge/new?type=Payment", "#fundTable");
    });

    it("passes the WCAG 2.2 AA checks on the funds page", () => {
        checkPage("/finance/funds", "#addNewFund");
    });

    it("passes the WCAG 2.2 AA checks on the admin dashboard", () => {
        checkPage("/admin/", ".page-body .card");
    });

    it("passes the WCAG 2.2 AA checks on the user list", () => {
        checkPage("/admin/system/users", "#user-listing-table");
    });
});
