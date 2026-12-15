/// <reference types="cypress" />

// Slice 5: events, check-in and groups.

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
const checkA11yNamed = (context) => {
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
                found.push(`${v.id} (${v.impact}) at ${Cypress.config("viewportWidth")}px: ${nodes.join(", ")}`);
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
        checkA11yNamed(".page-body");
    });
};

describe("ISKCON staff UI: events, check-in and groups", () => {
    let wasActive;
    let eventId;
    let rosterEventId;
    let groupId;
    const createdEventIds = [];

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(true);

        // Today's service, so the events dashboard has a row with its menu.
        cy.makePrivateAdminAPICall("POST", "/api/events/quick-create", { eventTypeId: 1 }, 200).then((response) => {
            eventId = response.body.eventId;
            if (response.body.created !== false) {
                createdEventIds.push(eventId);
            }
        });

        // A group-linked event on a date no other spec uses, so check-in shows the roster.
        const day = Math.floor(Date.now() / 1000) % 3000;
        const date = new Date(Date.UTC(2095, 0, 1 + day)).toISOString().slice(0, 10);
        cy.makePrivateAdminAPICall("POST", "/api/events/quick-create", { eventTypeId: 2, groupId: 1, date }, 200).then(
            (response) => {
                rosterEventId = response.body.eventId;
                if (response.body.created !== false) {
                    createdEventIds.push(rosterEventId);
                }
            },
        );

        cy.makePrivateAdminAPICall(
            "POST",
            "/api/groups/",
            { groupName: `Staff UI Spec ${Date.now()}`, description: "Synthetic group for the staff UI checks" },
            200,
        ).then((response) => {
            groupId = response.body.Id;
        });
    });

    after(() => {
        cy.cleanupEvents(createdEventIds);
        if (groupId) {
            cy.makePrivateAdminAPICall("DELETE", `/api/groups/${groupId}`, null, 200);
        }
        setPluginActive(wasActive);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("names each event's row menu after the event", () => {
        cy.visit("/event/dashboard");
        cy.get(".event-action-menu-placeholder [data-bs-toggle='dropdown']")
            .should("have.length.greaterThan", 0)
            .each(($button) => {
                expect($button.attr("aria-label")).to.match(/\S+: \S+/);
            });
    });

    it("names each group's row menu after the group", () => {
        cy.visit("/groups/dashboard");
        cy.get("#groupsTable [data-bs-toggle='dropdown']")
            .should("have.length.greaterThan", 0)
            .each(($button) => {
                expect($button.attr("aria-label")).to.match(/\S+: \S+/);
            });
    });

    it("ties every group setting label to its field", () => {
        cy.visit(`/groups/editor/${groupId}`);
        ["Name", "GroupType", "Description"].forEach((id) => {
            cy.get(`label[for='${id}']`).should("exist");
            cy.get(`#${id}`).should("exist");
        });
    });

    it("passes the WCAG 2.2 AA checks on the events dashboard", () => {
        checkPage("/event/dashboard", "[id^='month-'] .table");
    });

    it("passes the WCAG 2.2 AA checks on an event", () => {
        checkPage(`/event/view/${eventId}`, ".page-body .card");
    });

    it("passes the WCAG 2.2 AA checks in the event editor", () => {
        checkPage(`/event/editor/${eventId}`, "#event-editor-actions:not(.d-none)");
    });

    it("passes the WCAG 2.2 AA checks when choosing an event to check in to", () => {
        checkPage("/event/checkin", "#EventSelector");
    });

    it("passes the WCAG 2.2 AA checks on a group roster check-in", () => {
        checkPage(`/event/checkin/${rosterEventId}`, "#rosterGrid:not(.d-none)");
    });

    it("passes the WCAG 2.2 AA checks on the groups dashboard", () => {
        checkPage("/groups/dashboard", "#groupsTable tbody tr");
    });

    it("passes the WCAG 2.2 AA checks on a group", () => {
        checkPage("/groups/view/9", ".page-body .card");
    });

    it("passes the WCAG 2.2 AA checks in the group editor", () => {
        checkPage(`/groups/editor/${groupId}`, "#groupRoleTable tbody tr");
    });
});
