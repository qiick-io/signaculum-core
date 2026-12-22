import { describe, expect, it } from 'vite-plus/test';
import { isRoleExcluded, toggleRoleId } from './exclusive-role';

const superAdmin = { id: 1, name: 'super-admin' };
const admin = { id: 2, name: 'admin' };
const support = { id: 3, name: 'support' };
const roles = [superAdmin, admin, support];

describe('super-admin exclusivity', () => {
    it('clears the other roles when super-admin is selected', () => {
        expect(toggleRoleId([2, 3], superAdmin, true)).toEqual([1]);
    });

    it('combines and removes ordinary roles', () => {
        expect(toggleRoleId([2], support, true)).toEqual([2, 3]);
        expect(toggleRoleId([2, 3], admin, false)).toEqual([3]);
    });

    it('excludes the other roles only while super-admin is selected', () => {
        expect(isRoleExcluded([1], admin, roles)).toBe(true);
        expect(isRoleExcluded([1], superAdmin, roles)).toBe(false);
        expect(isRoleExcluded([2], support, roles)).toBe(false);
    });

    it('lets an old mixed group drop the extra role', () => {
        expect(isRoleExcluded([1, 2], admin, roles)).toBe(false);
        expect(toggleRoleId([1, 2], admin, false)).toEqual([1]);
    });
});
