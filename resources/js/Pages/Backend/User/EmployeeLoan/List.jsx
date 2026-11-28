import React, { useState, useEffect, useMemo } from "react";
import { Link, router, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { SidebarInset } from "@/Components/ui/sidebar";
import { Button } from "@/Components/ui/button";
import { Checkbox } from "@/Components/ui/checkbox";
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
import { Input } from "@/Components/ui/input";
import {
    Edit,
    Plus,
    Trash,
    Trash2,
    ChevronUp,
    ChevronDown,
} from "lucide-react";
import { Toaster } from "@/Components/ui/toaster";
import { useToast } from "@/hooks/use-toast";
import TableActions from "@/Components/shared/TableActions";
import PageHeader from "@/Components/PageHeader";
import Modal from "@/Components/Modal";
import { DrawerComponent } from "@/Components/DrawerComponent";
import { SearchableCombobox } from "@/Components/ui/searchable-combobox";
import { Label } from "@/Components/ui/label";
import InputError from "@/Components/InputError";
import DateTimePicker from "@/Components/DateTimePicker";
import { formatCurrency, parseDateObject } from "@/lib/utils";

const DeleteLoanModal = ({ show, onClose, onConfirm, processing }) => (
    <Modal show={show} onClose={onClose}>
        <form onSubmit={onConfirm}>
            <h2 className="text-lg font-medium">
                Are you sure you want to delete this employee loan?
            </h2>
            <div className="mt-6 flex justify-end">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={onClose}
                    className="mr-3"
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={processing}
                >
                    Delete
                </Button>
            </div>
        </form>
    </Modal>
);

const DeleteAllLoansModal = ({
    show,
    onClose,
    onConfirm,
    processing,
    count,
}) => (
    <Modal show={show} onClose={onClose}>
        <form onSubmit={onConfirm}>
            <h2 className="text-lg font-medium">
                Are you sure you want to delete {count} selected employee loan
                {count !== 1 ? "s" : ""}?
            </h2>
            <div className="mt-6 flex justify-end">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={onClose}
                    className="mr-3"
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={processing}
                >
                    Delete Selected
                </Button>
            </div>
        </form>
    </Modal>
);

const toDate = (value) => {
    if (!value) return null;
    if (value instanceof Date) return isNaN(value) ? null : value;
    const parsed = new Date(value);
    return isNaN(parsed) ? null : parsed;
};

const calculateTenureMonths = (startDate, endDate) => {
    const start = toDate(startDate);
    const end = toDate(endDate);
    if (!start || !end) return 0;

    let startMonth = new Date(start.getFullYear(), start.getMonth(), 1);
    let endMonth = new Date(end.getFullYear(), end.getMonth(), 1);

    if (endMonth < startMonth) {
        [startMonth, endMonth] = [endMonth, startMonth];
    }

    return Math.max(
        1,
        (endMonth.getFullYear() - startMonth.getFullYear()) * 12 +
            (endMonth.getMonth() - startMonth.getMonth()) +
            1
    );
};

const calculateMonthlyPreview = (totalAmount, startDate, endDate) => {
    const total = parseFloat(totalAmount);
    const months = calculateTenureMonths(startDate, endDate);
    if (!total || total <= 0 || !months) return null;
    return (total / months).toFixed(2);
};

const emptyForm = {
    employee_id: "",
    currency: "",
    total_amount: "",
    disbursement_date: "",
    start_date: "",
    end_date: "",
    payment_account_id: "",
    loan_account_id: "",
    notes: "",
};

export default function List({
    loans = [],
    meta = {},
    filters = {},
    trashed_loans = 0,
    employees = [],
    accounts = [],
    currencies = [],
}) {
    const { flash = {} } = usePage().props;
    const { toast } = useToast();
    const [selectedLoans, setSelectedLoans] = useState([]);
    const [isAllSelected, setIsAllSelected] = useState(false);
    const [search, setSearch] = useState(filters.search || "");
    const [perPage, setPerPage] = useState(meta.per_page || 50);
    const [currentPage, setCurrentPage] = useState(meta.current_page || 1);
    const [bulkAction, setBulkAction] = useState("");
    const [sorting, setSorting] = useState(
        filters.sorting || { column: "id", direction: "desc" }
    );

    const [showDeleteModal, setShowDeleteModal] = useState(false);
    const [showDeleteAllModal, setShowDeleteAllModal] = useState(false);
    const [loanToDelete, setLoanToDelete] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editDrawerOpen, setEditDrawerOpen] = useState(false);
    const [editingLoan, setEditingLoan] = useState(null);

    const { data, setData, post, errors, reset } = useForm({ ...emptyForm });

    const {
        data: editData,
        setData: setEditData,
        put,
        errors: editErrors,
        reset: resetEdit,
    } = useForm({ ...emptyForm });

    const createMonthlyPreview = useMemo(
        () =>
            calculateMonthlyPreview(
                data.total_amount,
                data.start_date,
                data.end_date
            ),
        [data.total_amount, data.start_date, data.end_date]
    );

    const editMonthlyPreview = useMemo(
        () =>
            calculateMonthlyPreview(
                editData.total_amount,
                editData.start_date,
                editData.end_date
            ),
        [editData.total_amount, editData.start_date, editData.end_date]
    );

    const handleSubmitLoan = (e) => {
        e.preventDefault();
        setProcessing(true);
        post(route("employee_loans.store"), {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setProcessing(false);
                setDrawerOpen(false);
            },
            onError: () => {
                setProcessing(false);
            },
        });
    };

    const handleEditLoan = (loan) => {
        if (!loan.editable) return;

        setEditingLoan(loan);
        setEditData({
            employee_id: loan.employee_id,
            currency: loan.currency,
            total_amount: loan.total_amount,
            disbursement_date: parseDateObject(loan.disbursement_date_raw),
            start_date: parseDateObject(loan.start_date_raw),
            end_date: parseDateObject(loan.end_date_raw),
            payment_account_id: loan.payment_account_id,
            loan_account_id: loan.loan_account_id,
            notes: loan.notes || "",
        });
        setEditDrawerOpen(true);
    };

    const handleUpdateLoan = (e) => {
        e.preventDefault();
        setProcessing(true);
        put(route("employee_loans.update", editingLoan.id), {
            preserveScroll: true,
            onSuccess: () => {
                resetEdit();
                setProcessing(false);
                setEditDrawerOpen(false);
                setEditingLoan(null);
            },
            onError: () => {
                setProcessing(false);
            },
        });
    };

    useEffect(() => {
        if (flash && flash.success) {
            toast({
                title: "Success",
                description: flash.success,
            });
        }

        if (flash && flash.error) {
            toast({
                variant: "destructive",
                title: "Error",
                description: flash.error,
            });
        }
    }, [flash, toast]);

    const toggleSelectAll = () => {
        if (isAllSelected) {
            setSelectedLoans([]);
        } else {
            setSelectedLoans(loans.map((loan) => loan.id));
        }
        setIsAllSelected(!isAllSelected);
    };

    const toggleSelectLoan = (id) => {
        if (selectedLoans.includes(id)) {
            setSelectedLoans(selectedLoans.filter((loanId) => loanId !== id));
            setIsAllSelected(false);
        } else {
            setSelectedLoans([...selectedLoans, id]);
            if (selectedLoans.length + 1 === loans.length) {
                setIsAllSelected(true);
            }
        }
    };

    const handleSearch = (e) => {
        e.preventDefault();
        const value = e.target.value;
        setSearch(value);

        router.get(
            route("employee_loans.index"),
            { search: value, page: 1, per_page: perPage },
            { preserveState: true }
        );
    };

    const handlePerPageChange = (value) => {
        setPerPage(value);
        router.get(
            route("employee_loans.index"),
            { search, page: 1, per_page: value },
            { preserveState: true }
        );
    };

    const handlePageChange = (page) => {
        setCurrentPage(page);
        router.get(
            route("employee_loans.index"),
            { search, page, per_page: perPage },
            { preserveState: true }
        );
    };

    const handleBulkAction = () => {
        if (bulkAction === "") return;

        if (selectedLoans.length === 0) {
            toast({
                variant: "destructive",
                title: "Error",
                description: "Please select at least one employee loan",
            });
            return;
        }

        if (bulkAction === "delete") {
            setShowDeleteAllModal(true);
        }
    };

    const handleDeleteConfirm = (id) => {
        setLoanToDelete(id);
        setShowDeleteModal(true);
    };

    const handleDelete = (e) => {
        e.preventDefault();
        setProcessing(true);

        router.delete(route("employee_loans.destroy", loanToDelete), {
            onSuccess: () => {
                setShowDeleteModal(false);
                setLoanToDelete(null);
                setProcessing(false);
            },
            onError: () => {
                setProcessing(false);
            },
        });
    };

    const handleDeleteAll = (e) => {
        e.preventDefault();
        setProcessing(true);

        router.post(
            route("employee_loans.bulk_destroy"),
            {
                ids: selectedLoans,
            },
            {
                onSuccess: () => {
                    setShowDeleteAllModal(false);
                    setSelectedLoans([]);
                    setIsAllSelected(false);
                    setProcessing(false);
                },
                onError: () => {
                    setProcessing(false);
                },
            }
        );
    };

    const handleSort = (column) => {
        let direction = "asc";
        if (sorting.column === column && sorting.direction === "asc") {
            direction = "desc";
        }
        setSorting({ column, direction });
        router.get(
            route("employee_loans.index"),
            { ...filters, sorting: { column, direction } },
            { preserveState: true }
        );
    };

    const renderSortIcon = (column) => {
        const isActive = sorting.column === column;
        return (
            <span className="inline-flex flex-col ml-1">
                <ChevronUp
                    className={`w-3 h-3 ${
                        isActive && sorting.direction === "asc"
                            ? "text-gray-800"
                            : "text-gray-300"
                    }`}
                />
                <ChevronDown
                    className={`w-3 h-3 -mt-1 ${
                        isActive && sorting.direction === "desc"
                            ? "text-gray-800"
                            : "text-gray-300"
                    }`}
                />
            </span>
        );
    };

    const renderPageNumbers = () => {
        const totalPages = meta.last_page;
        const pages = [];
        const maxPagesToShow = 5;

        let startPage = Math.max(
            1,
            currentPage - Math.floor(maxPagesToShow / 2)
        );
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
                    onClick={() => handlePageChange(i)}
                    className="mx-1"
                >
                    {i}
                </Button>
            );
        }

        return pages;
    };

    const renderLoanForm = ({
        formData,
        setFormData,
        formErrors,
        onSubmit,
        submitLabel,
        submittingLabel,
        idPrefix = "",
        monthlyPreview,
    }) => (
        <form onSubmit={onSubmit}>
            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}employee_id`}
                    className="md:col-span-2 col-span-12"
                >
                    Employee *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <div className="md:w-1/2 w-full">
                        <SearchableCombobox
                            options={employees.map((employee) => ({
                                id: employee.id,
                                name: employee.name,
                            }))}
                            value={formData.employee_id}
                            onChange={(value) =>
                                setFormData("employee_id", value)
                            }
                            placeholder="Select employee"
                        />
                    </div>
                    <InputError
                        message={formErrors.employee_id}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}currency`}
                    className="md:col-span-2 col-span-12"
                >
                    Currency *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <div className="md:w-1/2 w-full">
                        <SearchableCombobox
                            className="mt-1"
                            options={currencies.map((currency) => ({
                                id: currency.name,
                                value: currency.name,
                                label: currency.name,
                                name: `${currency.name} - ${currency.description} (${currency.exchange_rate})`,
                            }))}
                            value={formData.currency}
                            onChange={(selectedValue) =>
                                setFormData("currency", selectedValue)
                            }
                            placeholder="Select currency"
                        />
                    </div>
                    <InputError
                        message={formErrors.currency}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}total_amount`}
                    className="md:col-span-2 col-span-12"
                >
                    Total Amount *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <Input
                        id={`${idPrefix}total_amount`}
                        type="number"
                        step="0.01"
                        min="0.01"
                        value={formData.total_amount}
                        onChange={(e) =>
                            setFormData("total_amount", e.target.value)
                        }
                        className="md:w-1/2 w-full"
                    />
                    <InputError
                        message={formErrors.total_amount}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}disbursement_date`}
                    className="md:col-span-2 col-span-12"
                >
                    Disbursement Date *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <DateTimePicker
                        value={formData.disbursement_date}
                        onChange={(date) =>
                            setFormData("disbursement_date", date)
                        }
                        className="md:w-1/2 w-full"
                        required
                    />
                    <InputError
                        message={formErrors.disbursement_date}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}start_date`}
                    className="md:col-span-2 col-span-12"
                >
                    Repayment Start *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <DateTimePicker
                        value={formData.start_date}
                        onChange={(date) => setFormData("start_date", date)}
                        className="md:w-1/2 w-full"
                        required
                    />
                    <InputError
                        message={formErrors.start_date}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}end_date`}
                    className="md:col-span-2 col-span-12"
                >
                    Repayment End *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <DateTimePicker
                        value={formData.end_date}
                        onChange={(date) => setFormData("end_date", date)}
                        className="md:w-1/2 w-full"
                        required
                    />
                    <InputError
                        message={formErrors.end_date}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label className="md:col-span-2 col-span-12">
                    Monthly deduction (auto)
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <Input
                        type="text"
                        value={
                            monthlyPreview !== null
                                ? formatCurrency(
                                      monthlyPreview,
                                      formData.currency || undefined
                                  )
                                : ""
                        }
                        className="md:w-1/2 w-full bg-muted"
                        readOnly
                        placeholder="Enter total and repayment dates"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}payment_account_id`}
                    className="md:col-span-2 col-span-12"
                >
                    Bank account *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <div className="md:w-1/2 w-full">
                        <SearchableCombobox
                            options={accounts.map((account) => ({
                                id: account.id,
                                name: account.account_name,
                            }))}
                            value={formData.payment_account_id}
                            onChange={(value) =>
                                setFormData("payment_account_id", value)
                            }
                            placeholder="Select bank account"
                        />
                    </div>
                    <InputError
                        message={formErrors.payment_account_id}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}loan_account_id`}
                    className="md:col-span-2 col-span-12"
                >
                    Loan receivable account *
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <div className="md:w-1/2 w-full">
                        <SearchableCombobox
                            options={accounts.map((account) => ({
                                id: account.id,
                                name: account.account_name,
                            }))}
                            value={formData.loan_account_id}
                            onChange={(value) =>
                                setFormData("loan_account_id", value)
                            }
                            placeholder="Select loan receivable account"
                        />
                    </div>
                    <InputError
                        message={formErrors.loan_account_id}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="grid grid-cols-12 mt-2">
                <Label
                    htmlFor={`${idPrefix}notes`}
                    className="md:col-span-2 col-span-12"
                >
                    Notes
                </Label>
                <div className="md:col-span-10 col-span-12 md:mt-0 mt-2">
                    <Input
                        id={`${idPrefix}notes`}
                        type="text"
                        value={formData.notes}
                        onChange={(e) => setFormData("notes", e.target.value)}
                        className="md:w-1/2 w-full"
                    />
                    <InputError
                        message={formErrors.notes}
                        className="text-sm"
                    />
                </div>
            </div>

            <div className="mt-4">
                <Button type="submit" disabled={processing}>
                    {processing ? submittingLabel : submitLabel}
                </Button>
            </div>
        </form>
    );

    return (
        <AuthenticatedLayout>
            <Toaster />
            <SidebarInset>
                <div className="main-content">
                    <PageHeader
                        page="Employee Loans"
                        subpage="List"
                        url="employee_loans.index"
                    />
                    <div className="p-4">
                        <div className="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
                            <div className="flex flex-col md:flex-row gap-2">
                                <DrawerComponent
                                    position="right"
                                    width="w-4/5"
                                    title="Create Employee Loan"
                                    open={drawerOpen}
                                    onOpenChange={setDrawerOpen}
                                    trigger={
                                        <Button>
                                            <Plus className="w-4 h-4 mr-2" />
                                            Add Employee Loan
                                        </Button>
                                    }
                                >
                                    {renderLoanForm({
                                        formData: data,
                                        setFormData: setData,
                                        formErrors: errors,
                                        onSubmit: handleSubmitLoan,
                                        submitLabel: "Add Employee Loan",
                                        submittingLabel: "Submitting...",
                                        monthlyPreview: createMonthlyPreview,
                                    })}
                                </DrawerComponent>

                                <DrawerComponent
                                    position="right"
                                    width="w-4/5"
                                    title="Edit Employee Loan"
                                    open={editDrawerOpen}
                                    onOpenChange={setEditDrawerOpen}
                                >
                                    {renderLoanForm({
                                        formData: editData,
                                        setFormData: setEditData,
                                        formErrors: editErrors,
                                        onSubmit: handleUpdateLoan,
                                        submitLabel: "Update Employee Loan",
                                        submittingLabel: "Updating...",
                                        idPrefix: "edit_",
                                        monthlyPreview: editMonthlyPreview,
                                    })}
                                </DrawerComponent>

                                {trashed_loans > 0 && (
                                    <Link href={route("employee_loans.trash")}>
                                        <Button
                                            variant="outline"
                                            className="relative"
                                        >
                                            <Trash2 className="h-8 w-8" />
                                            <span className="absolute -top-2 -right-2 bg-red-500 text-white text-xs rounded-full h-6 w-6 flex items-center justify-center font-bold">
                                                {trashed_loans}
                                            </span>
                                        </Button>
                                    </Link>
                                )}
                            </div>
                            <div className="flex flex-col md:flex-row gap-4 md:items-center">
                                <Input
                                    placeholder="search employee loans..."
                                    value={search}
                                    onChange={(e) => handleSearch(e)}
                                    className="w-full md:w-80"
                                />
                            </div>
                        </div>

                        <div className="mb-4 flex flex-col md:flex-row gap-4 justify-between">
                            <div className="flex items-center gap-2">
                                <Select
                                    value={bulkAction}
                                    onValueChange={setBulkAction}
                                >
                                    <SelectTrigger className="w-[180px]">
                                        <SelectValue placeholder="Bulk actions" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="delete">
                                            Delete Selected
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <Button
                                    onClick={handleBulkAction}
                                    variant="outline"
                                >
                                    Apply
                                </Button>
                            </div>
                            <div className="flex items-center gap-2">
                                <span className="text-sm text-gray-500">
                                    Show
                                </span>
                                <Select
                                    value={perPage.toString()}
                                    onValueChange={handlePerPageChange}
                                >
                                    <SelectTrigger className="w-[80px]">
                                        <SelectValue placeholder="10" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="10">10</SelectItem>
                                        <SelectItem value="25">25</SelectItem>
                                        <SelectItem value="50">50</SelectItem>
                                        <SelectItem value="100">100</SelectItem>
                                    </SelectContent>
                                </Select>
                                <span className="text-sm text-gray-500">
                                    entries
                                </span>
                            </div>
                        </div>

                        <div className="rounded-md border overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-[50px]">
                                            <Checkbox
                                                checked={isAllSelected}
                                                onCheckedChange={
                                                    toggleSelectAll
                                                }
                                            />
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("employee_id")
                                            }
                                        >
                                            Employee{" "}
                                            {renderSortIcon("employee_id")}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("total_amount")
                                            }
                                        >
                                            Total{" "}
                                            {renderSortIcon("total_amount")}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("monthly_amount")
                                            }
                                        >
                                            Monthly{" "}
                                            {renderSortIcon("monthly_amount")}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("tenure_months")
                                            }
                                        >
                                            Tenure{" "}
                                            {renderSortIcon("tenure_months")}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("remaining_balance")
                                            }
                                        >
                                            Remaining{" "}
                                            {renderSortIcon(
                                                "remaining_balance"
                                            )}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("start_date")
                                            }
                                        >
                                            Period{" "}
                                            {renderSortIcon("start_date")}
                                        </TableHead>
                                        <TableHead
                                            className="cursor-pointer"
                                            onClick={() =>
                                                handleSort("status")
                                            }
                                        >
                                            Status {renderSortIcon("status")}
                                        </TableHead>
                                        <TableHead>Bank</TableHead>
                                        <TableHead>Receivable</TableHead>
                                        <TableHead className="text-right">
                                            Actions
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {loans.length > 0 ? (
                                        loans.map((loan) => {
                                            const actions = [];

                                            if (loan.editable) {
                                                actions.push({
                                                    label: "Edit",
                                                    icon: (
                                                        <Edit className="h-4 w-4" />
                                                    ),
                                                    onClick: () =>
                                                        handleEditLoan(loan),
                                                });
                                            }

                                            actions.push({
                                                label: "Delete",
                                                icon: (
                                                    <Trash className="h-4 w-4" />
                                                ),
                                                onClick: () =>
                                                    handleDeleteConfirm(
                                                        loan.id
                                                    ),
                                                destructive: true,
                                            });

                                            return (
                                                <TableRow key={loan.id}>
                                                    <TableCell>
                                                        <Checkbox
                                                            checked={selectedLoans.includes(
                                                                loan.id
                                                            )}
                                                            onCheckedChange={() =>
                                                                toggleSelectLoan(
                                                                    loan.id
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.employee?.name}
                                                    </TableCell>
                                                    <TableCell>
                                                        {formatCurrency(
                                                            loan.total_amount,
                                                            loan.currency
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {formatCurrency(
                                                            loan.monthly_amount,
                                                            loan.currency
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.tenure_months}{" "}
                                                        mo
                                                    </TableCell>
                                                    <TableCell>
                                                        {formatCurrency(
                                                            loan.remaining_balance,
                                                            loan.currency
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.start_date} →{" "}
                                                        {loan.end_date}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.status}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.payment_account}
                                                    </TableCell>
                                                    <TableCell>
                                                        {loan.loan_account}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <TableActions
                                                            actions={actions}
                                                        />
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    ) : (
                                        <TableRow>
                                            <TableCell
                                                colSpan={11}
                                                className="h-24 text-center"
                                            >
                                                No employee loans found.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {loans.length > 0 && meta.total > 0 && (
                            <div className="flex items-center justify-between mt-4">
                                <div className="text-sm text-gray-500">
                                    Showing {(currentPage - 1) * perPage + 1} to{" "}
                                    {Math.min(
                                        currentPage * perPage,
                                        meta.total
                                    )}{" "}
                                    of {meta.total} entries
                                </div>
                                <div className="flex items-center space-x-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => handlePageChange(1)}
                                        disabled={currentPage === 1}
                                    >
                                        First
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            handlePageChange(currentPage - 1)
                                        }
                                        disabled={currentPage === 1}
                                    >
                                        Previous
                                    </Button>
                                    {renderPageNumbers()}
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            handlePageChange(currentPage + 1)
                                        }
                                        disabled={
                                            currentPage === meta.last_page
                                        }
                                    >
                                        Next
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            handlePageChange(meta.last_page)
                                        }
                                        disabled={
                                            currentPage === meta.last_page
                                        }
                                    >
                                        Last
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </SidebarInset>

            <DeleteLoanModal
                show={showDeleteModal}
                onClose={() => setShowDeleteModal(false)}
                onConfirm={handleDelete}
                processing={processing}
            />

            <DeleteAllLoansModal
                show={showDeleteAllModal}
                onClose={() => setShowDeleteAllModal(false)}
                onConfirm={handleDeleteAll}
                processing={processing}
                count={selectedLoans.length}
            />
        </AuthenticatedLayout>
    );
}
