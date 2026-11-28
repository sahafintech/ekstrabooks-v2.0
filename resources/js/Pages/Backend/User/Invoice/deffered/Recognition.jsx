import React, { useEffect, useMemo, useState } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { SidebarInset } from "@/Components/ui/sidebar";
import PageHeader from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Checkbox } from "@/Components/ui/checkbox";
import { Input } from "@/Components/ui/input";
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/Components/ui/table";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/Components/ui/select";
import { SearchableCombobox } from "@/Components/ui/searchable-combobox";
import Modal from "@/Components/Modal";
import { Toaster } from "@/Components/ui/toaster";
import { useToast } from "@/hooks/use-toast";
import { formatCurrency } from "@/lib/utils";
import {
    AlertCircle,
    ChevronDown,
    ChevronRight,
    DollarSign,
    Eye,
    FileDown,
    Play,
    Receipt,
    RefreshCw,
} from "lucide-react";

const RecognitionStatusBadge = ({ status, duePendingCount = 0 }) => {
    const map = {
        full: { label: "Fully earned", className: "text-green-700 border-green-600" },
        partial: { label: "Partial", className: "text-amber-700 border-amber-600" },
        unearned: { label: "Unearned", className: "text-blue-700 border-blue-600" },
        no_schedule: { label: "No schedule", className: "text-gray-600 border-gray-400" },
    };
    const config = map[status] || map.no_schedule;

    return (
        <div className="flex flex-col gap-1 items-start">
            <Badge variant="outline" className={config.className}>
                {config.label}
            </Badge>
            {duePendingCount > 0 && (
                <Badge variant="outline" className="text-red-700 border-red-600">
                    {duePendingCount} due
                </Badge>
            )}
        </div>
    );
};

const PeriodStatusBadge = ({ status, isDue }) => {
    if (status === 1) {
        return (
            <Badge variant="outline" className="text-green-700 border-green-600">
                Earned
            </Badge>
        );
    }

    if (isDue) {
        return (
            <Badge variant="outline" className="text-red-700 border-red-600">
                Due / pending
            </Badge>
        );
    }

    return (
        <Badge variant="outline" className="text-blue-700 border-blue-600">
            Unearned
        </Badge>
    );
};

const SummaryCards = ({ summary = {} }) => {
    const currency = summary.currency || "USD";
    const cards = [
        {
            title: "Invoices",
            value: summary.total_invoices || 0,
            description: "Deferred invoices in scope",
            icon: Receipt,
            iconColor: "text-blue-500",
        },
        {
            title: "Total",
            value: formatCurrency({ amount: summary.total || 0, currency }),
            description: "Scheduled recognition amount",
            icon: DollarSign,
            iconColor: "text-slate-600",
        },
        {
            title: "Earned",
            value: formatCurrency({ amount: summary.earned || 0, currency }),
            description: "Already recognized to income",
            icon: DollarSign,
            iconColor: "text-green-600",
        },
        {
            title: "Unearned",
            value: formatCurrency({ amount: summary.unearned || 0, currency }),
            description: "Still in unearned revenue",
            icon: DollarSign,
            iconColor: "text-amber-600",
        },
        {
            title: "Due pending",
            value: summary.due_pending || 0,
            description: "Periods cron should have recognized",
            icon: AlertCircle,
            iconColor: "text-red-500",
        },
    ];

    return (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-5 gap-4 mb-6">
            {cards.map((card) => (
                <div key={card.title} className="bg-gray-100 rounded-lg p-4">
                    <div className="flex items-center justify-between pb-2">
                        <h3 className="text-base font-medium">{card.title}</h3>
                        <card.icon className={`h-7 w-7 ${card.iconColor}`} />
                    </div>
                    <div className="text-2xl font-bold">{card.value}</div>
                    <p className="text-xs text-muted-foreground">{card.description}</p>
                </div>
            ))}
        </div>
    );
};

const ConfirmRecognizeModal = ({ show, onClose, onConfirm, processing, title, description }) => (
    <Modal show={show} onClose={onClose}>
        <form onSubmit={onConfirm}>
            <h2 className="text-lg font-medium">{title}</h2>
            <p className="mt-2 text-sm text-muted-foreground">{description}</p>
            <div className="mt-6 flex justify-end">
                <Button type="button" variant="secondary" onClick={onClose} className="mr-3">
                    Cancel
                </Button>
                <Button type="submit" disabled={processing}>
                    {processing ? "Running..." : "Run recognition"}
                </Button>
            </div>
        </form>
    </Modal>
);

export default function Recognition({
    invoices = [],
    meta = {},
    filters = {},
    customers = [],
    summary = {},
}) {
    const { flash = {} } = usePage().props;
    const { toast } = useToast();

    const [search, setSearch] = useState(filters.search || "");
    const [perPage, setPerPage] = useState(meta.per_page || 50);
    const [currentPage, setCurrentPage] = useState(meta.current_page || 1);
    const [selectedCustomer, setSelectedCustomer] = useState(filters.customer_id || "");
    const [recognitionStatus, setRecognitionStatus] = useState(filters.recognition_status || "");
    const [selectedInvoiceIds, setSelectedInvoiceIds] = useState([]);
    const [selectedEarningIds, setSelectedEarningIds] = useState([]);
    const [expandedInvoiceIds, setExpandedInvoiceIds] = useState([]);
    const [processing, setProcessing] = useState(false);
    const [confirmMode, setConfirmMode] = useState(null);

    useEffect(() => {
        if (flash?.success) {
            toast({ title: "Success", description: flash.success });
        }
        if (flash?.error) {
            toast({ variant: "destructive", title: "Error", description: flash.error });
        }
    }, [flash, toast]);

    useEffect(() => {
        setCurrentPage(meta.current_page || 1);
        setPerPage(meta.per_page || 50);
        setSelectedInvoiceIds([]);
        setSelectedEarningIds([]);
    }, [invoices, meta.current_page, meta.per_page]);

    const selectableInvoices = useMemo(
        () => invoices.filter((invoice) => (invoice.due_pending_count || 0) > 0),
        [invoices]
    );

    const isAllSelected =
        selectableInvoices.length > 0 &&
        selectableInvoices.every((invoice) => selectedInvoiceIds.includes(invoice.id));

    const applyFilters = (overrides = {}) => {
        router.get(
            route("deffered_invoices.recognition"),
            {
                search,
                page: 1,
                per_page: perPage,
                customer_id: selectedCustomer,
                recognition_status: recognitionStatus,
                sorting: filters.sorting || { column: "id", direction: "desc" },
                ...overrides,
            },
            { preserveState: true }
        );
    };

    const toggleSelectAll = () => {
        if (isAllSelected) {
            setSelectedInvoiceIds([]);
        } else {
            setSelectedInvoiceIds(selectableInvoices.map((invoice) => invoice.id));
        }
    };

    const toggleSelectInvoice = (invoice) => {
        if ((invoice.due_pending_count || 0) <= 0) {
            return;
        }

        setSelectedInvoiceIds((current) =>
            current.includes(invoice.id)
                ? current.filter((id) => id !== invoice.id)
                : [...current, invoice.id]
        );
    };

    const toggleExpand = (invoiceId) => {
        setExpandedInvoiceIds((current) =>
            current.includes(invoiceId)
                ? current.filter((id) => id !== invoiceId)
                : [...current, invoiceId]
        );
    };

    const toggleSelectEarning = (earning) => {
        if (!earning.is_due) {
            return;
        }

        setSelectedEarningIds((current) =>
            current.includes(earning.id)
                ? current.filter((id) => id !== earning.id)
                : [...current, earning.id]
        );
    };

    const runRecognition = (payload) => {
        setProcessing(true);
        router.post(route("deffered_invoices.recognition.run"), payload, {
            preserveScroll: true,
            onFinish: () => {
                setProcessing(false);
                setConfirmMode(null);
                setSelectedInvoiceIds([]);
                setSelectedEarningIds([]);
            },
        });
    };

    const handleConfirm = (e) => {
        e.preventDefault();

        if (confirmMode === "selected_invoices") {
            runRecognition({ invoice_ids: selectedInvoiceIds });
            return;
        }

        if (confirmMode === "selected_periods") {
            runRecognition({ earning_ids: selectedEarningIds });
            return;
        }

        if (confirmMode === "all_due") {
            runRecognition({ recognize_all_due: true });
        }
    };

    const confirmCopy = {
        selected_invoices: {
            title: "Recognize selected invoices?",
            description:
                "This will post income for all due pending periods on the selected invoices (end date today or earlier).",
        },
        selected_periods: {
            title: "Recognize selected periods?",
            description:
                "This will post income only for the due pending periods you selected.",
        },
        all_due: {
            title: "Recognize all due periods?",
            description:
                "This runs the same recognition job as the cron for every due pending period in this business.",
        },
    };

    const renderPageNumbers = () => {
        const totalPages = meta.last_page || 1;
        const pages = [];
        const maxPagesToShow = 5;
        let startPage = Math.max(1, currentPage - Math.floor(maxPagesToShow / 2));
        let endPage = startPage + maxPagesToShow - 1;

        if (endPage > totalPages) {
            endPage = totalPages;
            startPage = Math.max(1, endPage - maxPagesToShow + 1);
        }

        for (let i = startPage; i <= endPage; i++) {
            pages.push(
                <Button
                    key={i}
                    variant={i === currentPage ? "default" : "outline"}
                    size="sm"
                    onClick={() => applyFilters({ page: i })}
                    className="mx-1"
                >
                    {i}
                </Button>
            );
        }

        return pages;
    };

    const exportRecognition = () => {
        window.location.href = route("deffered_invoices.recognition.export", {
            search,
            customer_id: selectedCustomer,
            recognition_status: recognitionStatus,
            sorting: filters.sorting || { column: "id", direction: "desc" },
        });
    };

    return (
        <AuthenticatedLayout>
            <Toaster />
            <SidebarInset>
                <div className="main-content">
                    <PageHeader
                        page="Deferred Invoices"
                        subpage="Recognition"
                        url="deffered_invoices.index"
                    />
                    <div className="p-4">
                        <SummaryCards summary={summary} />

                        <div className="flex flex-col xl:flex-row justify-between gap-4 mb-6">
                            <div className="flex flex-wrap gap-2">
                                <Link href={route("deffered_invoices.index")}>
                                    <Button variant="outline">Back to list</Button>
                                </Link>
                                <Button
                                    disabled={selectedInvoiceIds.length === 0 || processing}
                                    onClick={() => setConfirmMode("selected_invoices")}
                                >
                                    <Play className="w-4 h-4 mr-2" />
                                    Recognize selected ({selectedInvoiceIds.length})
                                </Button>
                                <Button
                                    variant="secondary"
                                    disabled={selectedEarningIds.length === 0 || processing}
                                    onClick={() => setConfirmMode("selected_periods")}
                                >
                                    <Play className="w-4 h-4 mr-2" />
                                    Recognize periods ({selectedEarningIds.length})
                                </Button>
                                <Button
                                    variant="outline"
                                    disabled={processing || (summary.due_pending || 0) === 0}
                                    onClick={() => setConfirmMode("all_due")}
                                >
                                    <RefreshCw className="w-4 h-4 mr-2" />
                                    Recognize all due
                                </Button>
                                <Button variant="outline" onClick={exportRecognition}>
                                    <FileDown className="w-4 h-4 mr-2" />
                                    Export Excel
                                </Button>
                            </div>

                            <div className="flex flex-col md:flex-row gap-3 md:items-center">
                                <Input
                                    value={search}
                                    placeholder="Search invoice / customer..."
                                    className="md:w-64"
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === "Enter") {
                                            applyFilters({ search: e.target.value, page: 1 });
                                        }
                                    }}
                                />
                                <SearchableCombobox
                                    options={[
                                        { id: "", name: "All customers" },
                                        ...customers.map((c) => ({
                                            id: c.id,
                                            name: c.name,
                                        })),
                                    ]}
                                    value={selectedCustomer}
                                    onChange={(value) => {
                                        setSelectedCustomer(value);
                                        applyFilters({ customer_id: value, page: 1 });
                                    }}
                                    placeholder="All customers"
                                    className="md:w-56"
                                />
                                <Select
                                    value={recognitionStatus || "all"}
                                    onValueChange={(value) => {
                                        const next = value === "all" ? "" : value;
                                        setRecognitionStatus(next);
                                        applyFilters({ recognition_status: next, page: 1 });
                                    }}
                                >
                                    <SelectTrigger className="md:w-48">
                                        <SelectValue placeholder="Recognition status" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All statuses</SelectItem>
                                        <SelectItem value="overdue">Due pending</SelectItem>
                                        <SelectItem value="unearned">Unearned</SelectItem>
                                        <SelectItem value="partial">Partial</SelectItem>
                                        <SelectItem value="full">Fully earned</SelectItem>
                                        <SelectItem value="no_schedule">No schedule</SelectItem>
                                    </SelectContent>
                                </Select>
                                <Select
                                    value={String(perPage)}
                                    onValueChange={(value) => {
                                        setPerPage(Number(value));
                                        applyFilters({ per_page: Number(value), page: 1 });
                                    }}
                                >
                                    <SelectTrigger className="w-28">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {[25, 50, 100, 200].map((size) => (
                                            <SelectItem key={size} value={String(size)}>
                                                {size}/page
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>

                        <div className="rounded-md border overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-10">
                                            <Checkbox
                                                checked={isAllSelected}
                                                onCheckedChange={toggleSelectAll}
                                                aria-label="Select all due invoices"
                                            />
                                        </TableHead>
                                        <TableHead className="w-10" />
                                        <TableHead>Invoice</TableHead>
                                        <TableHead>Customer</TableHead>
                                        <TableHead>Period</TableHead>
                                        <TableHead className="text-right">Total</TableHead>
                                        <TableHead className="text-right">Earned</TableHead>
                                        <TableHead className="text-right">Unearned</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead className="w-16" />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {invoices.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={10} className="text-center py-10 text-muted-foreground">
                                                No deferred invoices found.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        invoices.map((invoice) => {
                                            const expanded = expandedInvoiceIds.includes(invoice.id);
                                            const canSelect = (invoice.due_pending_count || 0) > 0;
                                            const currency = invoice.currency || summary.currency || "USD";

                                            return (
                                                <React.Fragment key={invoice.id}>
                                                    <TableRow className={canSelect ? "" : "opacity-90"}>
                                                        <TableCell>
                                                            <Checkbox
                                                                checked={selectedInvoiceIds.includes(invoice.id)}
                                                                disabled={!canSelect}
                                                                onCheckedChange={() => toggleSelectInvoice(invoice)}
                                                                aria-label={`Select invoice ${invoice.invoice_number}`}
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                onClick={() => toggleExpand(invoice.id)}
                                                            >
                                                                {expanded ? (
                                                                    <ChevronDown className="h-4 w-4" />
                                                                ) : (
                                                                    <ChevronRight className="h-4 w-4" />
                                                                )}
                                                            </Button>
                                                        </TableCell>
                                                        <TableCell>
                                                            <div className="font-medium">#{invoice.invoice_number}</div>
                                                            <div className="text-xs text-muted-foreground truncate max-w-[180px]">
                                                                {invoice.title}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell>{invoice.customer?.name || "—"}</TableCell>
                                                        <TableCell>
                                                            <div className="text-sm whitespace-nowrap">
                                                                {invoice.period_start_formatted || "—"}
                                                            </div>
                                                            <div className="text-xs text-muted-foreground whitespace-nowrap">
                                                                to {invoice.period_end_formatted || "—"}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="text-right whitespace-nowrap">
                                                            {formatCurrency({ amount: invoice.total || 0, currency })}
                                                        </TableCell>
                                                        <TableCell className="text-right whitespace-nowrap text-green-700">
                                                            {formatCurrency({ amount: invoice.earned || 0, currency })}
                                                        </TableCell>
                                                        <TableCell className="text-right whitespace-nowrap text-amber-700">
                                                            {formatCurrency({ amount: invoice.unearned || 0, currency })}
                                                        </TableCell>
                                                        <TableCell>
                                                            <RecognitionStatusBadge
                                                                status={invoice.recognition_status}
                                                                duePendingCount={invoice.due_pending_count}
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            <Link href={route("deffered_invoices.show", invoice.id)}>
                                                                <Button variant="ghost" size="icon">
                                                                    <Eye className="h-4 w-4" />
                                                                </Button>
                                                            </Link>
                                                        </TableCell>
                                                    </TableRow>

                                                    {expanded && (
                                                        <TableRow className="bg-muted/30">
                                                            <TableCell colSpan={10} className="p-0">
                                                                <div className="p-4">
                                                                    <div className="text-sm font-medium mb-2">
                                                                        Recognition periods ({invoice.earnings_count || 0})
                                                                    </div>
                                                                    {(invoice.earnings || []).length === 0 ? (
                                                                        <p className="text-sm text-muted-foreground">
                                                                            No earnings schedule on this invoice.
                                                                        </p>
                                                                    ) : (
                                                                        <Table>
                                                                            <TableHeader>
                                                                                <TableRow>
                                                                                    <TableHead className="w-10" />
                                                                                    <TableHead>Period</TableHead>
                                                                                    <TableHead>Days</TableHead>
                                                                                    <TableHead className="text-right">Amount</TableHead>
                                                                                    <TableHead>Status</TableHead>
                                                                                </TableRow>
                                                                            </TableHeader>
                                                                            <TableBody>
                                                                                {invoice.earnings.map((earning) => (
                                                                                    <TableRow key={earning.id}>
                                                                                        <TableCell>
                                                                                            <Checkbox
                                                                                                checked={selectedEarningIds.includes(earning.id)}
                                                                                                disabled={!earning.is_due}
                                                                                                onCheckedChange={() =>
                                                                                                    toggleSelectEarning(earning)
                                                                                                }
                                                                                            />
                                                                                        </TableCell>
                                                                                        <TableCell className="whitespace-nowrap">
                                                                                            {earning.start_date_formatted} →{" "}
                                                                                            {earning.end_date_formatted}
                                                                                        </TableCell>
                                                                                        <TableCell>{earning.number_of_days}</TableCell>
                                                                                        <TableCell className="text-right whitespace-nowrap">
                                                                                            {formatCurrency({
                                                                                                amount: earning.transaction_amount || 0,
                                                                                                currency: earning.currency || currency,
                                                                                            })}
                                                                                        </TableCell>
                                                                                        <TableCell>
                                                                                            <PeriodStatusBadge
                                                                                                status={earning.status}
                                                                                                isDue={earning.is_due}
                                                                                            />
                                                                                        </TableCell>
                                                                                    </TableRow>
                                                                                ))}
                                                                            </TableBody>
                                                                        </Table>
                                                                    )}
                                                                </div>
                                                            </TableCell>
                                                        </TableRow>
                                                    )}
                                                </React.Fragment>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {meta.last_page > 1 && (
                            <div className="flex justify-center mt-4">{renderPageNumbers()}</div>
                        )}
                    </div>
                </div>
            </SidebarInset>

            <ConfirmRecognizeModal
                show={!!confirmMode}
                onClose={() => setConfirmMode(null)}
                onConfirm={handleConfirm}
                processing={processing}
                title={confirmMode ? confirmCopy[confirmMode].title : ""}
                description={confirmMode ? confirmCopy[confirmMode].description : ""}
            />
        </AuthenticatedLayout>
    );
}
