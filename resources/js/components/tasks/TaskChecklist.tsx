import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { CheckSquare, Square, Plus, MoreHorizontal, Edit, Trash2, Calendar, User, List } from 'lucide-react';
import { Task, TaskChecklist as ChecklistItem, User as UserType } from '@/types';
import { toast } from '@/components/custom-toast';

interface Props {
    task: Task;
    checklist: ChecklistItem[];
    members: UserType[];
    onUpdate?: () => void;
}

export default function TaskChecklist({ task, checklist, members, onUpdate }: Props) {
    const [newItem, setNewItem] = useState('');
    const [bulkMode, setBulkMode] = useState(false);
    const [bulkText, setBulkText] = useState('');
    const [editingItem, setEditingItem] = useState<number | null>(null);
    const [editData, setEditData] = useState({
        title: '',
        assigned_to: '',
        due_date: ''
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!newItem.trim()) return;

        router.post(route('task-checklists.store', task.id), {
            title: newItem,
            assigned_to: '',
            due_date: ''
        }, {
            onSuccess: () => {
                setNewItem('');
                onUpdate?.();
            }
        });
    };

    const bulkTitles = bulkText.split('\n').map(l => l.trim()).filter(Boolean);

    const handleBulkSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (bulkTitles.length === 0) return;

        router.post(route('task-checklists.bulk-store', task.id), { titles: bulkTitles }, {
            preserveScroll: true,
            onSuccess: () => {
                toast.success(`${bulkTitles.length} ${bulkTitles.length === 1 ? 'item' : 'items'} added`);
                setBulkText('');
                setBulkMode(false);
                onUpdate?.();
            },
            onError: () => {
                toast.error('Failed to add items');
            },
        });
    };

    const handleToggle = (itemId: number) => {
        router.post(route('task-checklists.toggle', itemId), {}, {
            onSuccess: () => {
                onUpdate?.();
            }
        });
    };

    const handleEdit = (item: ChecklistItem) => {
        setEditingItem(item.id);
        setEditData({
            title: item.title,
            assigned_to: item.assigned_to?.id?.toString() || '',
            due_date: item.due_date || ''
        });
    };

    const handleUpdate = (itemId: number) => {
        router.put(route('task-checklists.update', itemId), editData, {
            onSuccess: () => {
                setEditingItem(null);
                setEditData({ title: '', assigned_to: '', due_date: '' });
                onUpdate?.();
            }
        });
    };

    const handleDelete = (itemId: number) => {
        if (confirm('Are you sure you want to delete this checklist item?')) {
            router.delete(route('task-checklists.destroy', itemId), {
                onSuccess: () => {
                    onUpdate?.();
                }
            });
        }
    };

    const completedCount = checklist.filter(item => item.is_completed).length;
    const progressPercentage = checklist.length > 0 ? (completedCount / checklist.length) * 100 : 0;

    return (
        <div className="space-y-4">
            {/* Progress Bar */}
            {checklist.length > 0 && (
                <div className="space-y-2">
                    <div className="flex items-center justify-between text-sm">
                        <span className="text-gray-600">Progress</span>
                        <span className="text-gray-600">{completedCount}/{checklist.length} completed</span>
                    </div>
                    <div className="w-full bg-gray-200 rounded-full h-2">
                        <div 
                            className="bg-green-600 h-2 rounded-full transition-all" 
                            style={{ width: `${progressPercentage}%` }}
                        />
                    </div>
                </div>
            )}

            {/* Checklist Items */}
            <div className="space-y-2">
                {checklist.map((item) => (
                    <div key={item.id} className="flex items-start space-x-3 p-3 border rounded-lg hover:bg-gray-50">
                        <button
                            onClick={() => handleToggle(item.id)}
                            className="mt-0.5 text-gray-400 hover:text-gray-600"
                        >
                            {item.is_completed ? (
                                <CheckSquare className="h-5 w-5 text-green-600" />
                            ) : (
                                <Square className="h-5 w-5" />
                            )}
                        </button>

                        <div className="flex-1 min-w-0">
                            {editingItem === item.id ? (
                                <div className="space-y-3">
                                    <Input
                                        value={editData.title}
                                        onChange={(e) => setEditData({...editData, title: e.target.value})}
                                        placeholder="Checklist item title"
                                    />
                                    <div className="grid grid-cols-2 gap-2">
                                        <Select 
                                            value={editData.assigned_to || 'unassigned'} 
                                            onValueChange={(value) => setEditData({...editData, assigned_to: value === 'unassigned' ? '' : value})}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Assign to" />
                                            </SelectTrigger>
                                            <SelectContent className="z-[9999]">
                                                <SelectItem value="unassigned">Unassigned</SelectItem>
                                                {members.map((member) => (
                                                    <SelectItem key={member.id} value={member.id.toString()}>
                                                        {member.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <Input
                                            type="date"
                                            value={editData.due_date}
                                            onChange={(e) => setEditData({...editData, due_date: e.target.value})}
                                        />
                                    </div>
                                    <div className="flex space-x-2">
                                        <Button size="sm" onClick={() => handleUpdate(item.id)}>
                                            Save
                                        </Button>
                                        <Button 
                                            size="sm" 
                                            variant="outline" 
                                            onClick={() => setEditingItem(null)}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                </div>
                            ) : (
                                <>
                                    <div className={`text-sm ${item.is_completed ? 'line-through text-gray-500' : 'text-gray-900'}`}>
                                        {item.title}
                                    </div>
                                    {(item.assigned_to || item.due_date) && (
                                        <div className="flex items-center space-x-4 mt-1 text-xs text-gray-500">
                                            {item.assigned_to && (
                                                <div className="flex items-center space-x-1">
                                                    <User className="h-3 w-3" />
                                                    <span>{item.assigned_to.name}</span>
                                                </div>
                                            )}
                                            {item.due_date && (
                                                <div className="flex items-center space-x-1">
                                                    <Calendar className="h-3 w-3" />
                                                    <span>{new Date(item.due_date).toLocaleDateString()}</span>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </>
                            )}
                        </div>

                        {(item.can_update || item.can_delete) && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="ghost" size="sm">
                                        <MoreHorizontal className="h-4 w-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" className="z-[9999]">
                                    {item.can_update && (
                                        <DropdownMenuItem onClick={() => handleEdit(item)}>
                                            <Edit className="h-4 w-4 mr-2" />
                                            Edit
                                        </DropdownMenuItem>
                                    )}
                                    {item.can_delete && (
                                        <DropdownMenuItem 
                                            onClick={() => handleDelete(item.id)}
                                            className="text-red-600"
                                        >
                                            <Trash2 className="h-4 w-4 mr-2" />
                                            Delete
                                        </DropdownMenuItem>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                ))}

                {checklist.length === 0 && (
                    <div className="text-center py-6 text-gray-500">
                        <CheckSquare className="h-8 w-8 mx-auto mb-2 text-gray-300" />
                        <p>No checklist items yet. Add your first item!</p>
                    </div>
                )}
            </div>

            {/* Add New Item(s) */}
            {bulkMode ? (
                <form onSubmit={handleBulkSubmit} className="space-y-2">
                    <Textarea
                        value={bulkText}
                        onChange={(e) => setBulkText(e.target.value)}
                        onKeyDown={(e) => {
                            // Ctrl/Cmd+Enter submits the whole list.
                            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') handleBulkSubmit(e);
                        }}
                        placeholder={"Paste or type one item per line...\nTitle tag\nMeta description\nAlt text"}
                        rows={4}
                        autoFocus
                    />
                    <div className="flex items-center justify-between">
                        <button
                            type="button"
                            onClick={() => { setBulkMode(false); setBulkText(''); }}
                            className="text-xs text-gray-500 hover:text-gray-700"
                        >
                            Add single instead
                        </button>
                        <div className="flex items-center space-x-2">
                            <span className="text-xs text-gray-500">
                                {bulkTitles.length} {bulkTitles.length === 1 ? 'item' : 'items'}
                            </span>
                            <Button type="submit" size="sm" disabled={bulkTitles.length === 0}>
                                <Plus className="h-4 w-4 mr-2" />
                                Add {bulkTitles.length > 0 ? bulkTitles.length : ''}
                            </Button>
                        </div>
                    </div>
                </form>
            ) : (
                <div className="space-y-2">
                    <form onSubmit={handleSubmit} className="flex space-x-2">
                        <Input
                            value={newItem}
                            onChange={(e) => setNewItem(e.target.value)}
                            placeholder="Add checklist item..."
                            className="flex-1"
                        />
                        <Button type="submit" size="sm" disabled={!newItem.trim()}>
                            <Plus className="h-4 w-4 mr-2" />
                            Add
                        </Button>
                    </form>
                    <button
                        type="button"
                        onClick={() => setBulkMode(true)}
                        className="flex items-center text-xs text-gray-500 hover:text-gray-700"
                    >
                        <List className="h-3 w-3 mr-1" />
                        Add multiple
                    </button>
                </div>
            )}
        </div>
    );
}