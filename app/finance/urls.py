from django.urls import path

from . import views

app_name = "finance"

urlpatterns = [
    path("", views.home, name="home"),
    path("start-deposit/", views.start_deposit, name="start_deposit"),
    path("funds/", views.fund_list, name="funds"),
    path("funds/add/", views.fund_edit, name="fund_add"),
    path("funds/<int:pk>/edit/", views.fund_edit, name="fund_edit"),
    path("funds/<int:pk>/toggle/", views.fund_toggle, name="fund_toggle"),
    path("funds/<int:pk>/delete/", views.fund_delete, name="fund_delete"),
    path("deposits/", views.deposit_list, name="deposits"),
    path("deposits/add/", views.deposit_add, name="deposit_add"),
    path("deposits/<int:pk>/", views.deposit_detail, name="deposit"),
    path("deposits/<int:pk>/gifts/add/", views.payment_add, name="payment_add"),
    path("deposits/<int:pk>/close/", views.deposit_close, name="deposit_close"),
    path("deposits/<int:pk>/reopen/", views.deposit_reopen, name="deposit_reopen"),
    path("deposits/<int:pk>/slip/", views.deposit_slip, name="deposit_slip"),
    path("deposits/<int:pk>/csv/", views.deposit_csv, name="deposit_csv"),
    path("gifts/<int:pk>/edit/", views.payment_edit, name="payment_edit"),
    path("gifts/<int:pk>/delete/", views.payment_delete, name="payment_delete"),
    path("pledges/", views.pledge_list, name="pledges"),
    path("pledges/add/", views.pledge_edit, name="pledge_add"),
    path("pledges/<int:pk>/edit/", views.pledge_edit, name="pledge_edit"),
    path("pledges/<int:pk>/delete/", views.pledge_delete, name="pledge_delete"),
    path("giving/person/<int:pk>/", views.person_giving, name="person_giving"),
    path("giving/family/<int:pk>/", views.family_giving, name="family_giving"),
    path("statements/", views.statement_list, name="statements"),
    path("statements/<int:year>/all.pdf", views.statements_all_pdf, name="statements_pdf"),
    path("statements/<int:year>/totals.csv", views.statements_csv, name="statements_csv"),
    path("statements/<int:year>/<str:kind>/<int:pk>.pdf", views.statement_pdf, name="statement_pdf"),
    path("receipts/<int:year>/issue/", views.receipts_issue, name="receipts_issue"),
    path("receipts/<int:number>.pdf", views.receipt_pdf, name="receipt_pdf"),
    path("gift-aid/", views.gift_aid, name="gift_aid"),
    path("gift-aid/start/", views.gift_aid_start, name="gift_aid_start"),
    path("gift-aid/claims/<int:pk>/", views.gift_aid_claim, name="gift_aid_claim"),
    path("gift-aid/claims/<int:pk>/schedule.csv", views.gift_aid_schedule, name="gift_aid_schedule"),
    path("gift-aid/declarations/<int:pk>/", views.gift_aid_declare, name="gift_aid_declare"),
    path("reports/funds/", views.report_funds, name="report_funds"),
    path("reports/lapsed/", views.report_lapsed, name="report_lapsed"),
]
